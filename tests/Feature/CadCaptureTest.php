<?php

namespace Tests\Feature;

use App\Models\CadCapturePhoto;
use App\Models\CadDrawing;
use App\Models\CadPipeObservation;
use App\Models\Company;
use App\Models\Site;
use App\Models\User;
use App\Services\Drawings\CadConversionBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CadCaptureTest extends TestCase
{
    use RefreshDatabase;

    private CadDrawing $drawing;

    private User $actor;

    private Site $site;

    private string $url;

    private array $point;

    private array $segment;

    private const DXF = "0\nSECTION\n2\nENTITIES\n0\nLINE\n10\n0\n20\n0\n11\n100\n21\n50\n0\nENDSEC\n0\nEOF\n";

    private function marks(): array
    {
        $base = ['color' => '#38bdf8', 'opacity' => 1, 'width' => 2, 'size' => 3, 'pattern' => 'solid', 'text' => '', 'locked' => false];

        return [$base + ['id' => 'camera-A', 'kind' => 'pin', 'points' => [['x' => 10, 'y' => 10]]],
            $base + ['id' => 'pipe-A', 'kind' => 'route', 'points' => [['x' => 0, 'y' => 0], ['x' => 20, 'y' => 10]]]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        config(['cad.disk' => 'local', 'cad.converter_binary' => null]);
        $company = Company::create(['code' => 'CAPTURE', 'name' => 'Capture test', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $company->id, 'code' => 'CAPTURE', 'name' => 'Capture test', 'status' => 'active']);
        $this->actor = User::factory()->create(['access_role' => 'super_admin', 'access_scope' => 'all_sites', 'account_status' => 'active']);
        $this->actingAs($this->actor);
        $id = $this->postJson('/admin-api/cad', ['site_id' => $this->site->id, 'title' => 'Capture test', 'file' => UploadedFile::fake()->createWithContent('plan.dxf', self::DXF)])->assertCreated()->json('id');
        $this->drawing = CadDrawing::findOrFail($id);
        $this->putJson('/admin-api/cad/'.$id, ['revision' => 1, 'dxf' => self::DXF, 'markups' => $this->marks()])->assertOk();
        $this->drawing->refresh();
        $this->url = '/admin-api/cad/'.$id.'/capture';
        $this->point = $this->postJson($this->url.'/points', ['id' => (string) Str::uuid(), 'revision' => 2, 'markupId' => 'camera-A', 'title' => 'C-01'])->assertCreated()->json();
        $this->segment = $this->postJson($this->url.'/segments', ['id' => (string) Str::uuid(), 'revision' => 2, 'markupId' => 'pipe-A', 'title' => 'P-01'])->assertCreated()->json();
    }

    private function image(int $width = 1024, int $height = 512): UploadedFile
    {
        return UploadedFile::fake()->image('360.jpg', $width, $height);
    }

    private function upload(array $replace = [])
    {
        return $this->postJson($this->url.'/photos', array_replace(['id' => (string) Str::uuid(), 'revision' => 2, 'pointId' => $this->point['id'], 'capturedAt' => '2026-12-01T14:00', 'timeZone' => 'America/New_York', 'file' => $this->image()], $replace));
    }

    private function observation(string $photoId, array $replace = []): array
    {
        return array_replace(['requestKey' => (string) Str::uuid(), 'revision' => 2, 'version' => 1, 'status' => 'installed', 'captureId' => $photoId, 'yaw' => 35.5, 'pitch' => 20, 'observedOn' => '2026-12-01', 'note' => '배관 설치를 사진과 현장 기록으로 확인', 'reviewed' => true], $replace);
    }

    public function test_photo_original_is_preserved_and_private_derivative_is_bounded_and_idempotent(): void
    {
        $file = $this->image(5000, 2500);
        $sha = hash_file('sha256', $file->getRealPath());
        $photo = $this->upload(['file' => $file])->assertCreated()->assertJsonPath('capturedAt', '2026-12-01T19:00:00+00:00')->assertJsonPath('capturedLocal', '2026-12-01T14:00')->json();
        $stored = CadCapturePhoto::findOrFail($photo['id']);
        $this->assertSame($sha, hash('sha256', Storage::disk('local')->get($stored->original_path)));
        $this->assertSame($sha, $stored->sha256);
        $preview = $this->get($photo['imageUrl'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->streamedContent();
        $this->assertSame([4096, 2048], array_slice(getimagesizefromstring($preview), 0, 2));
        $this->assertSame($sha, hash('sha256', $this->get($photo['originalUrl'])->assertOk()->streamedContent()));
        $this->upload(['id' => $photo['id'], 'file' => $file])->assertCreated()->assertJsonPath('id', $photo['id']);
        $this->upload(['file' => $file])->assertCreated()->assertJsonPath('id', $photo['id']);
        $this->assertDatabaseCount('cad_capture_photos', 1);
        $this->assertCount(2, Storage::disk('local')->allFiles('cad/'.$this->drawing->id.'/capture'));
    }

    public function test_status_confirmation_correction_and_retries_preserve_history_without_quantity_writes(): void
    {
        $photo = $this->upload()->assertCreated()->json('id');
        $url = $this->url.'/segments/'.$this->segment['id'];
        $payload = $this->observation($photo);
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('status', 'installed')->assertJsonPath('version', 2);
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('version', 2);
        $this->putJson($url, $this->observation($photo))->assertConflict();
        $this->putJson($url, array_replace($payload, ['note' => 'same key changed content']))->assertConflict();
        $this->putJson($url, $this->observation($photo, ['version' => 2, 'status' => 'not_installed', 'note' => '앞 구간을 잘못 확인하여 정정']))->assertOk()->assertJsonPath('version', 3);
        $this->putJson($url, $this->observation($photo, ['version' => 3, 'status' => 'unknown', 'captureId' => null, 'yaw' => null, 'pitch' => null, 'note' => '가림 구간으로 확인 보류']))->assertOk()->assertJsonPath('status', 'unknown')->assertJsonPath('version', 4);
        $this->getJson($url.'/history')->assertOk()->assertJsonCount(3, 'items')->assertJsonPath('items.0.status', 'unknown')->assertJsonPath('items.2.status', 'installed')->assertJsonPath('items.2.captureId', $photo);
        $this->getJson($this->url.'?revision=2')->assertOk()->assertJsonPath('segments.0.status', 'unknown')->assertJsonPath('segments.0.version', 4);
        $this->assertDatabaseCount('claim_work_records', 0);
        $this->assertDatabaseCount('cad_pipe_observations', 3);
    }

    public function test_confirmation_needs_photo_direction_review_note_and_matching_capture_day(): void
    {
        $photo = $this->upload()->assertCreated()->json('id');
        foreach ([['captureId' => null], ['yaw' => null], ['pitch' => null], ['reviewed' => false], ['note' => '   '], ['observedOn' => '2026-11-30'], ['yaw' => 181], ['pitch' => -91], ['status' => 'approved']] as $invalid) {
            $this->putJson($this->url.'/segments/'.$this->segment['id'], $this->observation($photo, $invalid))->assertUnprocessable();
        }
        $this->assertDatabaseCount('cad_pipe_observations', 0);
    }

    public function test_revision_changes_do_not_remap_evidence_and_old_revisions_do_not_show_future_confirmations(): void
    {
        $photo = $this->upload()->assertCreated()->json('id');
        $this->putJson('/admin-api/cad/'.$this->drawing->id, ['revision' => 2, 'dxf' => self::DXF, 'markups' => $this->marks()])->assertOk();
        $this->getJson($this->url.'?revision=3')->assertOk()->assertJsonPath('points.0.needsReview', false);
        $this->putJson($this->url.'/segments/'.$this->segment['id'], $this->observation($photo))->assertConflict();
        $this->putJson($this->url.'/segments/'.$this->segment['id'], $this->observation($photo, ['revision' => 3]))->assertOk();
        $this->getJson($this->url.'?revision=2')->assertOk()->assertJsonPath('segments.0.status', 'unknown')->assertJsonPath('canManage', false);
        $marks = $this->marks();
        $marks[0]['points'][0]['x'] = 80;
        $marks[1]['points'][1]['x'] = 90;
        $this->putJson('/admin-api/cad/'.$this->drawing->id, ['revision' => 3, 'dxf' => self::DXF, 'markups' => $marks])->assertOk();
        $this->getJson($this->url.'?revision=4')->assertOk()->assertJsonPath('points.0.needsReview', true)->assertJsonPath('segments.0.needsReview', true);
        $this->upload(['revision' => 4])->assertConflict();
        $this->putJson($this->url.'/segments/'.$this->segment['id'], $this->observation($photo, ['revision' => 4, 'version' => 2]))->assertConflict();
        $this->putJson('/admin-api/cad/'.$this->drawing->id, ['revision' => 4, 'dxf' => self::DXF, 'markups' => []])->assertOk();
        $this->getJson($this->url.'?revision=5')->assertOk()->assertJsonPath('points.0.present', false)->assertJsonPath('segments.0.present', false);
        $this->getJson($this->url.'?revision=1')->assertOk()->assertJsonCount(0, 'points')->assertJsonCount(0, 'captures')->assertJsonCount(0, 'segments');
    }

    public function test_cross_drawing_media_points_and_evidence_are_rejected(): void
    {
        $photo = $this->upload()->assertCreated()->json('id');
        $other = $this->postJson('/admin-api/cad', ['site_id' => $this->site->id, 'title' => 'Other drawing', 'file' => UploadedFile::fake()->createWithContent('other.dxf', self::DXF)])->assertCreated()->json('id');
        $this->get('/admin-api/cad/'.$other.'/capture/photos/'.$photo.'/image')->assertNotFound();
        $this->getJson('/admin-api/cad/'.$other.'/capture/segments/'.$this->segment['id'].'/history')->assertNotFound();
        $this->putJson('/admin-api/cad/'.$other.'/capture/segments/'.$this->segment['id'], $this->observation($photo, ['revision' => 1]))->assertNotFound();
        $this->postJson('/admin-api/cad/'.$other.'/capture/photos', ['id' => (string) Str::uuid(), 'revision' => 1, 'pointId' => $this->point['id'], 'capturedAt' => '2026-12-01T14:00', 'timeZone' => 'UTC', 'file' => $this->image()])->assertNotFound();
    }

    public function test_site_scope_and_read_only_permissions_cover_media_and_mutations(): void
    {
        $photo = $this->upload()->assertCreated()->json();
        $other = Site::create(['company_id' => $this->site->company_id, 'code' => 'OTHER-CAP', 'name' => 'Other', 'status' => 'active']);
        $viewer = User::factory()->create(['access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site', 'allowed_site_id' => $other->id]);
        $this->actingAs($viewer)->getJson($this->url.'?revision=2')->assertNotFound();
        $this->get($photo['imageUrl'])->assertNotFound();
        $this->get($photo['originalUrl'])->assertNotFound();
        $viewer->update(['access_role' => 'payroll', 'access_scope' => 'all_sites']);
        $this->actingAs($viewer->fresh())->getJson($this->url.'?revision=2')->assertOk()->assertJsonPath('canManage', false);
        $this->putJson($this->url.'/segments/'.$this->segment['id'], $this->observation($photo['id']))->assertForbidden();
        $this->upload()->assertForbidden();
    }

    public function test_invalid_image_and_capture_times_leave_no_files_or_records(): void
    {
        foreach ([['file' => $this->image(1024, 1024)], ['file' => UploadedFile::fake()->createWithContent('bad.jpg', 'not jpeg')], ['capturedAt' => '2026-03-08T02:30'], ['capturedAt' => '2026-11-01T01:30'], ['capturedAt' => '2099-01-01T12:00'], ['timeZone' => 'invalid/timezone']] as $invalid) {
            $this->upload($invalid)->assertUnprocessable();
        }
        $this->assertDatabaseCount('cad_capture_photos', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles('cad/'.$this->drawing->id.'/capture'));
    }

    public function test_low_memory_does_not_publish_missing_photos(): void
    {
        $disk = Storage::disk('local');
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->mock(CadConversionBudget::class)->shouldReceive('memory')->once()->andReturn(['limit' => 128 * 1048576, 'used' => 100 * 1048576]);
        $this->upload()->assertUnprocessable();
        $this->assertDatabaseCount('cad_capture_photos', 0);
    }

    public function test_failed_derivative_storage_removes_new_original_and_preserves_existing_captures(): void
    {
        $existing = $this->upload()->assertCreated()->json('id');
        $disk = Storage::disk('local');
        $mock = \Mockery::mock($disk)->makePartial();
        $mock->shouldReceive('put')->withArgs(fn ($path) => str_ends_with($path, '/view.jpg'))->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($mock);
        $this->upload(['capturedAt' => '2026-12-02T14:00'])->assertStatus(503);
        $this->assertDatabaseCount('cad_capture_photos', 1);
        $this->assertNotNull(CadCapturePhoto::find($existing));
        $this->assertCount(2, $disk->allFiles('cad/'.$this->drawing->id.'/capture'));
    }

    public function test_registration_rejects_wrong_markup_types_and_reused_request_ids(): void
    {
        $this->postJson($this->url.'/points', ['id' => (string) Str::uuid(), 'revision' => 2, 'markupId' => 'pipe-A', 'title' => 'Bad'])->assertUnprocessable();
        $this->postJson($this->url.'/segments', ['id' => (string) Str::uuid(), 'revision' => 2, 'markupId' => 'camera-A', 'title' => 'Bad'])->assertUnprocessable();
        $this->postJson($this->url.'/points', ['id' => $this->point['id'], 'revision' => 2, 'markupId' => 'camera-A', 'title' => 'Different'])->assertConflict();
        $this->postJson($this->url.'/points', ['id' => (string) Str::uuid(), 'revision' => 2, 'markupId' => 'camera-A', 'title' => 'C-01'])->assertCreated()->assertJsonPath('id', $this->point['id']);
        $this->assertDatabaseCount('cad_capture_points', 1);
    }

    public function test_prior_capture_cannot_overwrite_newer_observation_and_existing_history_is_immutable(): void
    {
        $older = $this->upload()->assertCreated()->json('id');
        $newer = $this->upload(['capturedAt' => '2026-12-02T10:00'])->assertCreated()->json('id');
        $this->putJson($this->url.'/segments/'.$this->segment['id'], $this->observation($newer, ['observedOn' => '2026-12-02']))->assertOk();
        $this->putJson($this->url.'/segments/'.$this->segment['id'], $this->observation($older, ['version' => 2, 'status' => 'not_installed']))->assertUnprocessable();
        $this->assertDatabaseCount('cad_pipe_observations', 1);
        $this->expectException(ValidationException::class);
        CadPipeObservation::first()->update(['status' => 'not_installed']);
    }

    public function test_underlying_dxf_change_requires_new_registration_even_if_overlay_did_not_move(): void
    {
        $photo = $this->upload()->assertCreated()->json('id');
        $changed = str_replace("11\n100", "11\n200", self::DXF);
        $this->putJson('/admin-api/cad/'.$this->drawing->id, ['revision' => 2, 'dxf' => $changed, 'markups' => $this->marks()])->assertOk();
        $this->getJson($this->url.'?revision=3')->assertOk()->assertJsonPath('points.0.needsReview', true)->assertJsonPath('segments.0.needsReview', true);
        $this->putJson($this->url.'/segments/'.$this->segment['id'], $this->observation($photo, ['revision' => 3]))->assertConflict();
    }

    public function test_history_paginates_without_loading_every_observation_into_context(): void
    {
        $source = $this->drawing->revisions()->where('revision', 2)->firstOrFail();
        for ($version = 2; $version <= 103; $version++) {
            CadPipeObservation::create(['id' => (string) Str::uuid(), 'cad_pipe_segment_id' => $this->segment['id'], 'cad_drawing_revision_id' => $source->id, 'version' => $version, 'status' => 'unknown', 'observed_on' => '2026-12-01', 'note' => 'Synthetic history '.$version, 'fingerprint' => hash('sha256', (string) $version), 'created_by' => $this->actor->id, 'created_at' => now()]);
        }
        $this->getJson($this->url.'?revision=2')->assertOk()->assertJsonPath('segments.0.version', 103);
        $this->getJson($this->url.'/segments/'.$this->segment['id'].'/history')->assertOk()->assertJsonCount(100, 'items')->assertJsonPath('items.0.version', 103)->assertJsonPath('nextBeforeVersion', 4);
        $this->getJson($this->url.'/segments/'.$this->segment['id'].'/history?beforeVersion=4')->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('items.0.version', 3)->assertJsonPath('nextBeforeVersion', null);
    }
}
