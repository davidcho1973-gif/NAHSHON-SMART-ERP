<?php

namespace Tests\Feature;

use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkFollowup;
use App\Services\WorkFollowup\OperationalFollowupDiscovery;
use App\Services\WorkFollowup\OperationalFollowupSources;
use App\Services\WorkFollowup\WorkFollowupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OperationalFollowupDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Site $site;

    private CommunicationRoom $room;

    private OperationalFollowupSources $sources;

    protected function setUp(): void
    {
        parent::setUp();
        $company = Company::create(['code' => 'OPFOLLOW', 'name' => 'Synthetic', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'OPFOLLOW', 'name' => 'Synthetic', 'status' => 'active']);
        $this->actor = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $this->room = CommunicationRoom::create(['company_id' => $company->id, 'site_id' => $this->site->id, 'name' => 'Synthetic', 'type' => CommunicationRoom::TYPE_TOPIC, 'status' => 'active', 'payload' => ['work_followup_enabled' => true, 'work_followup_enabled_by' => $this->actor->id]]);
        $this->sources = new class extends OperationalFollowupSources
        {
            public array $states = [];

            public bool $sqlFailure = false;

            public array $calls = [];

            public function candidates(User $actor, string $type, int $siteId, int $afterId, int $limit = 50): array
            {
                $this->calls[] = [$type, $afterId];

                return $type === 'material_return' ? array_slice(array_values(array_filter(array_keys($this->states), fn ($id) => $id > $afterId)), 0, $limit) : [];
            }

            public function snapshot(User $actor, string $type, int $id): array
            {
                if ($this->sqlFailure && $id === 1) {
                    DB::select('SELECT * FROM synthetic_missing_followup_table');
                }

                return $this->states[$id];
            }
        };
        $this->app->instance(OperationalFollowupSources::class, $this->sources);
    }

    private function state(int $id, bool $complete = false): array
    {
        return ['company_id' => $this->site->company_id, 'site_id' => $this->site->id, 'title' => 'Return '.$id, 'stage' => 'finance_review', 'next_action' => 'Check supplier evidence', 'complete' => $complete, 'cancelled' => false, 'fingerprint' => 'revision-'.$id.'-'.(int) $complete, 'source_url' => '/attendance-app/material-stock', 'due_at' => null];
    }

    public function test_repeated_discovery_finishes_only_from_ledger_and_reopens_correction(): void
    {
        $this->sources->states[1] = $this->state(1);
        $discovery = app(OperationalFollowupDiscovery::class);
        $this->assertSame(1, $discovery->run()['tracked']);
        $this->assertSame(1, $discovery->run()['tracked']);
        $this->assertDatabaseCount('work_followups', 1);
        $row = WorkFollowup::sole();
        $this->assertSame('verification', $row->status);
        $this->assertNull($row->assignee_id);
        try {
            app(WorkFollowupService::class)->observe($this->actor, $row->id, ['key' => 'claim', 'kind' => 'confirm_completion', 'text' => 'Done', 'evidence_ref' => 'human-confirmation:Done']);
            $this->fail('A chat claim must not close a canonical ledger task.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->sources->states[1] = $this->state(1, true);
        $discovery->run();
        $this->assertSame('completed', $row->fresh()->status);
        $this->assertNull($row->fresh()->next_check_at);
        $this->sources->states[1] = $this->state(1) + [];
        $this->sources->states[1]['fingerprint'] = 'corrected-3';
        $discovery->run();
        $this->assertSame('verification', $row->fresh()->status);
        $this->assertNull($row->fresh()->completed_at);
        $this->assertNotNull($row->fresh()->next_check_at);
    }

    public function test_sql_failure_is_isolated_and_next_item_and_cursor_are_saved(): void
    {
        $this->sources->states = [1 => $this->state(1), 2 => $this->state(2)];
        $this->sources->sqlFailure = true;
        $result = app(OperationalFollowupDiscovery::class)->run();
        $this->assertSame(1, $result['failed']);
        $this->assertSame(1, $result['tracked']);
        $this->assertDatabaseHas('work_followups', ['source_id' => '2']);
        $this->assertSame(2, data_get($this->room->fresh()->payload, 'operational_followup_cursors.material_return'));
        $this->assertNotEmpty(data_get($this->room->fresh()->payload, 'operational_followup_checks.material_return.message'));
    }

    public function test_bounded_scan_does_not_starve_later_items_and_skips_already_resolved(): void
    {
        for ($id = 1; $id <= 51; $id++) {
            $this->sources->states[$id] = $this->state($id, $id < 51);
        }
        $discovery = app(OperationalFollowupDiscovery::class);
        $this->assertSame(50, $discovery->run()['visited']);
        $this->assertDatabaseCount('work_followups', 0);
        $this->assertSame(1, $discovery->run()['visited']);
        $this->assertDatabaseHas('work_followups', ['source_id' => '51']);
        $this->assertSame(50, $discovery->run()['visited']);
        $this->assertDatabaseCount('work_followups', 1);
    }

    public function test_disabled_private_and_wrong_company_sources_never_create_tasks(): void
    {
        $this->sources->states[1] = $this->state(1);
        $this->room->update(['type' => CommunicationRoom::TYPE_GROUP]);
        $this->assertSame(0, app(OperationalFollowupDiscovery::class)->run()['visited']);
        $this->room->update(['type' => CommunicationRoom::TYPE_TOPIC, 'payload' => ['work_followup_enabled' => false]]);
        $this->assertSame(0, app(OperationalFollowupDiscovery::class)->run()['visited']);
        $this->room->update(['payload' => ['work_followup_enabled' => true, 'work_followup_enabled_by' => $this->actor->id]]);
        $this->sources->states[1]['company_id']++;
        $this->assertSame(1, app(OperationalFollowupDiscovery::class)->run()['failed']);
        $this->assertDatabaseCount('work_followups', 0);
        $this->assertDatabaseCount('communication_notifications', 0);
    }
}
