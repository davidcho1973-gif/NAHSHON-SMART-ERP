<?php

namespace Tests\Feature;

use App\Jobs\SendPurchaseInquiry;
use App\Models\AiJob;
use App\Models\CommunicationMessage;
use App\Models\CommunicationNotification;
use App\Models\CommunicationRoom;
use App\Models\Company;
use App\Models\MaterialReceipt;
use App\Models\MobileExpense;
use App\Models\Project;
use App\Models\PurchaseReceiptAllocation;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestAttachment;
use App\Models\PurchaseRequestEvent;
use App\Models\PurchaseRequestOrder;
use App\Models\Site;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WbsItem;
use App\Services\Communication\RoomStreamService;
use App\Services\Finance\MaterialReceiptExpenseConnector;
use App\Services\Inventory\MaterialReceiptService;
use App\Services\Procurement\PurchaseRequestService;
use App\Support\PurchaseAccess;
use App\Support\WorkerDeviceSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class PurchaseRequestWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private Site $otherSite;

    private User $requester;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Storage::fake('local');
        config(['filesystems.wbs_photos_disk' => 'local']);
        $this->company = Company::create(['code' => 'PR-CO', 'name' => 'Purchase Co', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $this->company->id, 'code' => 'PR-1', 'name' => 'Purchase site', 'status' => 'active']);
        $this->otherSite = Site::create(['company_id' => $this->company->id, 'code' => 'PR-2', 'name' => 'Other site', 'status' => 'active']);
        $this->requester = $this->user();
        $this->buyer = $this->user(['purchase_request_enabled' => false, 'purchase_buy_enabled' => true, 'access_role' => 'admin']);
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'access_role' => 'site_manager', 'account_status' => 'active', 'access_scope' => 'site',
            'allowed_company_id' => $this->company->id, 'allowed_site_id' => $this->site->id,
            'purchase_request_enabled' => true, 'purchase_buy_enabled' => false,
        ], $attributes));
    }

    private function payload(array $extra = []): array
    {
        return array_merge(['site_id' => $this->site->id, 'need_by' => '2026-10-03', 'request_key' => (string) Str::uuid(),
            'lines' => [['name' => 'Copper elbow', 'specification' => '3/4 inch', 'quantity' => 10, 'unit' => 'EA', 'product_url' => 'https://example.com/elbow']]], $extra);
    }

    private function purchaseRoom(): CommunicationRoom
    {
        $room = CommunicationRoom::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => '자재구매 신청방', 'type' => CommunicationRoom::TYPE_GROUP, 'status' => 'active', 'created_by_id' => $this->requester->id]);
        foreach ([$this->requester, $this->buyer] as $user) {
            $room->members()->create(['user_id' => $user->id, 'role' => 'member', 'status' => 'active']);
        }

        return $room;
    }

    public function test_explicit_source_requires_confirmation_and_rejects_changed_or_cross_room_sources(): void
    {
        $room = $this->purchaseRoom();
        $source = CommunicationMessage::create(['communication_room_id' => $room->id, 'sender_user_id' => $this->requester->id,
            'kind' => 'message', 'status' => 'active', 'body' => 'Copper elbow 3/4 inch 10 EA']);
        $context = app(PurchaseRequestService::class)->sourceContext($source);
        $payload = $this->payload(['communication_room_id' => $room->id, 'source_message_id' => $source->id, 'source_fingerprint' => $context['fingerprint']]);
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests', $payload)->assertUnprocessable();
        $payload['source_confirmed'] = true;
        $row = $this->postJson('/purchase-requests', $payload)->assertOk()->json('request');
        $this->assertSame($source->id, $row['origin']['id']);
        $this->assertSame('3/4 inch', $row['lines'][0]['specification']);
        $this->assertEquals(10, $row['lines'][0]['quantity']);
        $card = app(PurchaseRequestService::class)->roomCards([$row['id']], $room, $this->requester)[$row['id']];
        $this->assertSame('3/4 inch', $card['specification']);
        $this->assertStringContainsString('?focus='.$source->id, $card['origin']['url']);
        $source->update(['body' => 'Updated quantity']);
        $this->assertTrue(app(PurchaseRequestService::class)->roomCards([$row['id']], $room, $this->requester)[$row['id']]['origin']['changed']);
        $payload['request_key'] = (string) Str::uuid();
        $this->postJson('/purchase-requests', $payload)->assertConflict();
        $other = $this->purchaseRoom();
        $payload['communication_room_id'] = $other->id;
        $this->postJson('/purchase-requests', $payload)->assertNotFound();
        $payload['communication_room_id'] = $room->id;
        $source->update(['removed_at' => now()]);
        $this->postJson('/purchase-requests', $payload)->assertNotFound();
        $this->assertTrue(app(PurchaseRequestService::class)->roomCards([$row['id']], $room, $this->requester)[$row['id']]['origin']['removed']);
        $this->assertDatabaseCount('purchase_requests', 1);
    }

    public function test_room_submission_posts_one_card_and_updates_it_from_the_canonical_request(): void
    {
        $room = $this->purchaseRoom();
        $payload = $this->payload(['communication_room_id' => $room->id]);
        $row = $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests', $payload)->assertOk()->json('request');
        $this->postJson('/purchase-requests', $payload)->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseCount('communication_messages', 1);
        $message = CommunicationMessage::sole();
        $this->assertSame(PurchaseRequest::class, $message->related_type);
        $stream = app(RoomStreamService::class)->since($room, $this->requester, 0);
        $this->assertSame('Copper elbow', $stream['messages'][0]['purchaseCard']['title']);
        $this->assertSame('요청됨', $stream['messages'][0]['purchaseCard']['status']);
        $this->assertSame('/attendance-app/purchase-requests?room_id='.$room->id.'&request='.$row['id'], $stream['messages'][0]['purchaseCard']['url']);
        $this->assertArrayNotHasKey('amount', $stream['messages'][0]['purchaseCard']);
        $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/action', [
            'action' => 'needs_info', 'reason' => 'size', 'version' => $row['version'],
        ])->assertOk();
        $updated = app(RoomStreamService::class)->since($room, $this->buyer, $message->id, 0, $stream['cursor']);
        $this->assertSame($message->id, $updated['messages'][0]['id']);
        $this->assertSame('정보 필요', $updated['messages'][0]['purchaseCard']['status']);
        $this->assertSame('/?view=purchase-requests&request='.$row['id'], $updated['messages'][0]['purchaseCard']['url']);
        $this->assertDatabaseCount('communication_messages', 1);
        $this->actingAsPurchaseUser($this->requester)->get(route('communication.show', $room))->assertOk()
            ->assertSee('chat-purchase-new')->assertSee('chat-purchase-dialog')->assertSee('data-compose-menu', false)
            ->assertDontSee('data-receipt-mode', false);
    }

    public function test_room_filter_and_summary_sharing_do_not_grant_full_purchase_access(): void
    {
        $room = $this->purchaseRoom();
        $private = $this->createRequest();
        $shared = $this->createRequest(['communication_room_id' => $room->id]);
        $this->assertDatabaseCount('communication_messages', 1);
        $this->getJson('/purchase-requests?room_id='.$room->id)->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.id', $shared['id']);
        $this->get('/attendance-app/purchase-requests?room_id='.$room->id.'&embedded=1')->assertOk()->assertSee('자재구매 신청방')->assertSee('pr-embedded');
        $peer = $this->user(['purchase_request_enabled' => false]);
        $room->members()->create(['user_id' => $peer->id, 'role' => 'member', 'status' => 'active']);
        $this->actingAsPurchaseUser($peer);
        $card = app(RoomStreamService::class)->since($room, $peer, 0)['messages'][0]['purchaseCard'];
        $this->assertSame('Copper elbow', $card['title']);
        $this->assertNull($card['url']);
        $this->assertNull($card['print_url']);
        $this->get('/purchase-requests/'.$shared['id'].'/print')->assertForbidden();
        $this->getJson('/purchase-requests/'.$private['id'])->assertForbidden();
    }

    public function test_room_site_picker_remains_a_json_list_when_earlier_sites_are_filtered_out(): void
    {
        $room = $this->purchaseRoom();
        $this->otherSite->update(['name' => 'A earlier site']);
        $this->site->update(['name' => 'Z room site']);
        $this->requester->forceFill(['access_scope' => 'all_sites'])->save();
        $this->actingAsPurchaseUser($this->requester)->getJson('/purchase-requests?room_id='.$room->id)
            ->assertOk()->assertJsonCount(1, 'sites')->assertJsonPath('sites.0.id', $this->site->id);
    }

    public function test_room_association_rejects_private_room_outsiders_and_mismatched_sites(): void
    {
        $room = $this->purchaseRoom();
        $this->actingAsPurchaseUser($this->user())->postJson('/purchase-requests', $this->payload(['communication_room_id' => $room->id]))->assertNotFound();
        $this->get('/attendance-app/purchase-requests?room_id='.$room->id.'&embedded=1')->assertNotFound();
        $this->requester->forceFill(['access_scope' => 'all_sites'])->save();
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests', $this->payload([
            'communication_room_id' => $room->id, 'site_id' => $this->otherSite->id,
        ]))->assertUnprocessable();
        $room->update(['status' => 'archived']);
        $this->postJson('/purchase-requests', $this->payload(['communication_room_id' => $room->id]))->assertNotFound();
        $this->assertDatabaseCount('purchase_requests', 0);
        $this->assertDatabaseCount('communication_messages', 0);
    }

    public function test_unknown_product_quantity_can_be_requested_but_must_be_resolved_before_ordering(): void
    {
        $row = $this->createRequest(['lines' => [['name' => '배관 연결 작업용 자재', 'quantity' => null, 'unit' => null]]]);
        $this->assertNull($row['lines'][0]['quantity']);
        $this->assertSame('submitted', $row['status']);
        $this->actingAsPurchaseUser($this->buyer)->getJson('/purchase-requests?desk=1')->assertOk()->assertJsonPath('rows.0.status', 'submitted');
        $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'order', 'version' => $row['version']])->assertUnprocessable();
        $confirmed = $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'resolve', 'version' => $row['version'],
            'lines' => [['name' => '엘보', 'quantity' => 20, 'unit' => 'EA', 'specification' => '승인 규격 확인']]])
            ->assertOk()->json('request');
        $this->assertEquals(20, $confirmed['lines'][0]['quantity']);
        $this->assertSame('submitted', $confirmed['status']);
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests/'.$row['id'].'/action',
            ['action' => 'resolve', 'version' => $confirmed['version'], 'lines' => [['name' => 'x', 'quantity' => 1, 'unit' => 'EA']]])->assertForbidden();
    }

    public function test_requester_product_identity_survives_handoff_and_buyer_cannot_replace_it(): void
    {
        $line = array_merge($this->payload()['lines'][0], ['manufacturer' => 'Test maker', 'model_number' => 'TEST-075', 'product_confirmed' => true]);
        $row = $this->createRequest(['lines' => [$line]]);
        $selected = $row['lines'][0];
        $this->assertSame('TEST-075', $selected['model_number']);
        $this->assertTrue($selected['product_confirmed']);
        $this->actingAsPurchaseUser($this->buyer)->getJson('/purchase-requests/'.$row['id'])
            ->assertJsonPath('request.lines.0.manufacturer', 'Test maker')->assertJsonPath('request.lines.0.product_confirmed', true);
        foreach (['name' => 'Different fitting', 'manufacturer' => 'Other maker', 'model_number' => 'TEST-100', 'specification' => '1 inch', 'product_url' => 'https://example.com/other'] as $field => $value) {
            $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'resolve', 'version' => $row['version'],
                'lines' => [array_merge($selected, [$field => $value, 'product_confirmed' => false])]])->assertUnprocessable();
        }
        $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'resolve', 'version' => $row['version'],
            'lines' => [$this->payload()['lines'][0]]])->assertUnprocessable();
        $this->assertDatabaseHas('purchase_request_lines', ['id' => $selected['id'], 'model_number' => 'TEST-075', 'product_confirmed' => true]);
        $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'resolve', 'version' => $row['version'],
            'lines' => [array_merge($selected, ['quantity' => 12, 'product_confirmed' => false])]])
            ->assertOk()->assertJsonPath('request.lines.0.quantity', 12)->assertJsonPath('request.lines.0.product_confirmed', true);
    }

    public function test_only_requester_can_attest_or_reselect_a_product_when_asked_for_information(): void
    {
        $row = $this->createRequest();
        $line = array_merge($row['lines'][0], ['manufacturer' => 'Test maker', 'model_number' => 'TEST-075', 'product_confirmed' => true]);
        $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/action', [
            'action' => 'resolve', 'version' => $row['version'], 'lines' => [$line],
        ])->assertUnprocessable();
        $needs = $this->postJson('/purchase-requests/'.$row['id'].'/action', [
            'action' => 'needs_info', 'version' => $row['version'], 'reason' => 'size',
        ])->assertOk()->json('request');
        $action = ['action' => 'clarify', 'version' => $needs['version'], 'lines' => [$line]];
        $this->postJson('/purchase-requests/'.$row['id'].'/action', $action)->assertForbidden();
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests/'.$row['id'].'/action', $action)
            ->assertOk()->assertJsonPath('request.lines.0.model_number', 'TEST-075')->assertJsonPath('request.lines.0.product_confirmed', true);
    }

    public function test_requester_page_prioritizes_product_selection_and_versions_assets_by_content(): void
    {
        $this->actingAsPurchaseUser($this->requester)->get('/attendance-app/purchase-requests')
            ->assertOk()->assertSee('Gemini로 자재 검색')->assertSee('Gemini로 링크 읽기')->assertSee('링크 그대로 담기')->assertSee('원하는 제품 확인')
            ->assertDontSee('사무실에서 확인해 구매합니다.')
            ->assertSee('purchase-common.js?v='.substr(hash_file('sha256', public_path('js/purchase-common.js')), 0, 16), false)
            ->assertSee('purchase-requests-mobile.js?v='.substr(hash_file('sha256', public_path('js/purchase-requests-mobile.js')), 0, 16), false);
    }

    public function test_printable_requisition_uses_saved_product_details_and_request_photos_without_buyer_evidence(): void
    {
        $row = $this->createRequest(['note' => '<script>unsafe</script>', 'lines' => [array_merge($this->payload()['lines'][0],
            ['manufacturer' => 'Test maker', 'model_number' => 'TEST-075', 'product_confirmed' => true])]]);
        $model = PurchaseRequest::findOrFail($row['id']);
        $photo = $model->attachments()->create(['purpose' => 'request', 'disk' => 'local', 'path' => 'label.jpg', 'name' => 'request-label.jpg', 'mime' => 'image/jpeg', 'size' => 20]);
        $model->attachments()->create(['purpose' => 'order', 'disk' => 'local', 'path' => 'private.pdf', 'name' => 'PRIVATE-INVOICE.pdf', 'mime' => 'application/pdf', 'size' => 20]);
        $url = '/purchase-requests/'.$row['id'].'/print';
        foreach ([$this->requester, $this->buyer] as $user) {
            $response = $this->actingAsPurchaseUser($user)->get($url)->assertOk()
                ->assertSee('자재·장비 구매신청서')->assertSee($row['form_number'])->assertSee('TEST-075')
                ->assertSee('요청자가 제품·규격 확인')->assertSee('request-label.jpg')->assertSee('인쇄 · PDF 저장')
                ->assertSee('/attachments/'.$photo->id.'/download', false)->assertSee('&lt;script&gt;unsafe&lt;/script&gt;', false)
                ->assertDontSee('PRIVATE-INVOICE')->assertDontSee('<script>unsafe', false);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
        $this->actingAsPurchaseUser($this->user())->get($url)->assertNotFound();
        $this->actingAsPurchaseUser($this->user(['purchase_buy_enabled' => true, 'allowed_site_id' => $this->otherSite->id]))->get($url)->assertNotFound();
    }

    public function test_supplier_confirmation_is_explicit_and_a_changed_delivery_date_requires_reconfirmation(): void
    {
        $row = $this->createRequest();
        $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/action',
            ['action' => 'supplier_confirm', 'version' => $row['version'], 'eta' => '2026-10-05', 'note' => 'Confirmed'])->assertUnprocessable();
        $ordered = $this->order($this->evidence($row));
        $this->assertSame('ordered', $ordered['status']);
        $confirmed = $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'supplier_confirm',
            'version' => $ordered['version'], 'eta' => '2026-10-05', 'note' => 'Supplier confirmed first truck at 07:00'])->assertOk()->json('request');
        $this->assertSame('supplier_confirmed', $confirmed['status']);
        $this->getJson('/purchase-requests?desk=1&status=supplier_confirmed')->assertOk()->assertJsonPath('rows.0.status', 'supplier_confirmed');
        $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'eta', 'version' => $confirmed['version'],
            'eta' => '2026-10-06'])->assertOk()->assertJsonPath('request.status', 'ordered');
    }

    public function test_inquiry_email_is_scoped_selective_and_idempotent(): void
    {
        config(['mail.default' => 'smtp']);
        $row = $this->createRequest();
        $this->actingAsPurchaseUser($this->buyer);
        $payload = ['to' => 'vendor@example.test', 'subject' => 'Quote request', 'body' => 'Please quote',
            'attachment_ids' => [], 'request_key' => (string) Str::uuid()];
        $this->postJson('/purchase-requests/'.$row['id'].'/email', $payload)->assertOk()->assertJsonPath('delivery', 'queued');
        $this->postJson('/purchase-requests/'.$row['id'].'/email', $payload)->assertOk()->assertJsonPath('replayed', true);
        Bus::assertDispatched(SendPurchaseInquiry::class, 1);
        Bus::assertDispatched(SendPurchaseInquiry::class, fn ($job) => $job->connection === 'document-analysis' && $job->queue === 'purchases');
        $this->postJson('/purchase-requests/'.$row['id'].'/email', array_merge($payload, ['body' => 'Changed']))->assertConflict();
        $this->postJson('/purchase-requests/'.$row['id'].'/email', array_merge($payload,
            ['request_key' => (string) Str::uuid(), 'attachment_ids' => [999999]]))->assertUnprocessable();
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests/'.$row['id'].'/email', $payload)->assertForbidden();
    }

    public function test_inquiry_worker_sends_selected_materials_once_and_rechecks_permissions(): void
    {
        config(['mail.default' => 'smtp']);
        $row = $this->createRequest();
        $this->actingAsPurchaseUser($this->buyer);
        $file = $this->postJson('/purchase-requests/'.$row['id'].'/attachments', ['purpose' => 'request',
            'file' => UploadedFile::fake()->createWithContent('drawing.pdf', "%PDF-1.4\nselected drawing")])->assertOk()->json('attachment');
        $payload = ['to' => 'vendor@example.test', 'subject' => 'Quote request', 'body' => 'Please quote',
            'attachment_ids' => [$file['id']], 'request_key' => (string) Str::uuid()];
        $this->postJson('/purchase-requests/'.$row['id'].'/email', $payload)->assertOk();
        $event = PurchaseRequestEvent::where('purchase_request_id', $row['id'])->where('action', 'email')->firstOrFail();
        Mail::shouldReceive('raw')->once()->andReturnUsing(function ($body, $callback): void {
            $message = new Message(new Email);
            $callback($message);
            $this->assertSame('Please quote', $body);
            $this->assertSame('vendor@example.test', $message->getSymfonyMessage()->getTo()[0]->getAddress());
            $this->assertCount(1, $message->getSymfonyMessage()->getAttachments());
        });
        $job = new SendPurchaseInquiry($event->id);
        $job->handle(app(PurchaseRequestService::class));
        $this->assertSame('sent', $event->fresh()->data['delivery']);
        $job->handle(app(PurchaseRequestService::class));
        $this->postJson('/purchase-requests/'.$row['id'].'/email', array_merge($payload, ['request_key' => (string) Str::uuid()]))->assertOk();
        $second = PurchaseRequestEvent::where('purchase_request_id', $row['id'])->where('action', 'email')->latest('id')->firstOrFail();
        $this->buyer->forceFill(['purchase_buy_enabled' => false])->save();
        (new SendPurchaseInquiry($second->id))->handle(app(PurchaseRequestService::class));
        $this->assertSame('failed', $second->fresh()->data['delivery']);
    }

    private function createRequest(array $extra = []): array
    {
        return $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests', $this->payload($extra))
            ->assertOk()->assertJsonPath('success', true)->json('request');
    }

    private function evidence(array $row): array
    {
        return $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/attachments', [
            'purpose' => 'order', 'file' => UploadedFile::fake()->createWithContent('order.pdf', "%PDF-1.4\norder proof"),
        ])->assertOk()->json('request');
    }

    private function order(array $row, array $extra = []): array
    {
        $row = $this->evidence($row);

        return $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/action', array_merge([
            'action' => 'order', 'version' => $row['version'], 'request_key' => (string) Str::uuid(),
            'vendor' => 'Supplier', 'order_number' => 'PO-'.Str::random(8), 'amount' => 125.50, 'currency' => 'USD',
        ], $extra))->assertOk()->json('request');
    }

    private function receipt(float $qty = 10, array $extra = []): MaterialReceipt
    {
        $receipt = MaterialReceipt::create(array_merge(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'status' => 'confirmed', 'received_on' => '2026-10-03', 'vendor' => 'Supplier', 'confirmed_by_id' => $this->buyer->id, 'confirmed_at' => now()], $extra));
        $receipt->lines()->create(['name' => 'Copper elbow', 'quantity' => $qty, 'unit' => 'EA']);

        return $receipt;
    }

    private function receive(array $row, MaterialReceipt $receipt, float $qty)
    {
        return $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/action', [
            'action' => 'receive', 'version' => $row['version'], 'receipt_id' => $receipt->id,
            'allocations' => [['request_line_id' => $row['lines'][0]['id'], 'receipt_line_id' => $receipt->lines()->first()->id, 'quantity' => $qty]],
        ]);
    }

    public function test_explicit_grant_is_required_and_revocation_is_immediate(): void
    {
        foreach (['admin', 'site_manager', 'worker', 'foreman', 'vendor_admin', 'viewer'] as $role) {
            $user = $this->user(['access_role' => $role, 'purchase_request_enabled' => in_array($role, ['worker', 'foreman', 'vendor_admin', 'viewer'], true)]);
            $this->actingAsPurchaseUser($user)->postJson('/purchase-requests', $this->payload())->assertForbidden();
        }
        $row = $this->createRequest();
        $this->requester->forceFill(['purchase_request_enabled' => false])->save();
        $this->actingAsPurchaseUser($this->requester)->getJson('/purchase-requests/'.$row['id'])->assertForbidden();
        $this->assertSame(1, PurchaseRequest::count());
    }

    public function test_requester_and_buyer_site_boundaries_are_checked_on_server(): void
    {
        $row = $this->createRequest();
        $other = $this->user();
        $this->actingAsPurchaseUser($other)->getJson('/purchase-requests/'.$row['id'])->assertNotFound();
        $this->getJson('/purchase-requests')->assertOk()->assertJsonCount(0, 'rows');
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests', $this->payload(['site_id' => $this->otherSite->id]))->assertForbidden();
        $this->buyer->forceFill(['allowed_site_id' => $this->otherSite->id])->save();
        $this->actingAsPurchaseUser($this->buyer)->getJson('/purchase-requests/'.$row['id'])->assertNotFound();
        $this->getJson('/purchase-requests?desk=1')->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_super_admin_can_request_without_a_separate_grant_but_suspension_still_blocks_access(): void
    {
        $owner = $this->user(['access_role' => 'super_admin', 'purchase_request_enabled' => false]);
        $this->actingAsPurchaseUser($owner)->get('/attendance-app?tab=home')
            ->assertOk()->assertSee('/attendance-app/purchase-requests', false);
        $this->postJson('/purchase-requests', $this->payload())->assertOk();
        $owner->forceFill(['account_status' => 'suspended'])->save();
        $this->assertFalse(PurchaseAccess::canRequest($owner));
    }

    public function test_requester_cannot_process_purchase_and_phone_only_buyer_cannot_execute(): void
    {
        $row = $this->createRequest();
        $action = ['action' => 'review', 'version' => $row['version']];
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests/'.$row['id'].'/action', $action)->assertForbidden();
        $this->actingAsPurchaseUser($this->buyer)->withSession([WorkerDeviceSession::FLAG => true])->postJson('/purchase-requests/'.$row['id'].'/action', $action)->assertForbidden();
        $this->getJson('/purchase-requests?desk=1')->assertForbidden();
        $this->assertSame('submitted', PurchaseRequest::find($row['id'])->status);
    }

    public function test_create_retries_are_idempotent_and_conflicting_reuse_is_rejected(): void
    {
        $payload = $this->payload();
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests', $payload)->assertOk();
        $this->postJson('/purchase-requests', $payload)->assertOk()->assertJsonPath('replayed', true);
        $payload['lines'][0]['quantity'] = 50;
        $this->postJson('/purchase-requests', $payload)->assertStatus(409);
        $this->assertSame(1, PurchaseRequest::count());
        $this->assertSame(1, PurchaseRequestEvent::where('action', 'submit')->count());
    }

    public function test_reason_buttons_send_one_private_notification_and_ignore_no_op(): void
    {
        $row = $this->createRequest();
        $action = ['action' => 'hold', 'version' => $row['version'], 'reason' => 'budget', 'request_key' => (string) Str::uuid()];
        $result = $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/action', $action)->assertOk()->json('request');
        $this->postJson('/purchase-requests/'.$row['id'].'/action', $action)->assertOk()->assertJsonPath('replayed', true);
        $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'hold', 'version' => $result['version'], 'reason' => 'budget'])->assertOk()->assertJsonPath('unchanged', true);
        $notifications = CommunicationNotification::where('user_id', $this->requester->id)->get();
        $this->assertCount(1, $notifications);
        $this->assertSame('예산 확인', $notifications->first()->body);
        $this->assertStringContainsString('request='.$row['id'], $notifications->first()->action_url);
        $this->assertSame(1, PurchaseRequestEvent::where('action', 'hold')->count());
    }

    public function test_stale_version_and_missing_reason_cannot_overwrite_another_change(): void
    {
        $row = $this->createRequest();
        $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'hold', 'version' => $row['version']])->assertUnprocessable();
        $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'review', 'version' => $row['version']])->assertOk();
        $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'hold', 'version' => $row['version'], 'reason' => 'budget'])->assertStatus(409);
        $this->assertSame('reviewing', PurchaseRequest::find($row['id'])->status);
    }

    public function test_order_requires_real_private_evidence_and_requester_never_receives_costs(): void
    {
        $row = $this->createRequest();
        $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/action', [
            'action' => 'order', 'version' => $row['version'], 'vendor' => 'Supplier', 'order_number' => 'PO-NOPROOF',
        ])->assertUnprocessable();
        $this->assertSame(0, PurchaseRequestOrder::count());
        $ordered = $this->order($row);
        $this->assertSame('ordered', $ordered['status']);
        $this->assertSame(125.5, $ordered['amount']);
        $own = $this->actingAsPurchaseUser($this->requester)->getJson('/purchase-requests/'.$row['id'])->assertOk()->json('request');
        $this->assertArrayNotHasKey('amount', $own);
        $this->assertArrayNotHasKey('amount', $own['orders'][0]);
        $this->assertCount(0, $own['attachments']);
        $file = PurchaseRequestAttachment::first();
        $this->get('/purchase-requests/'.$row['id'].'/attachments/'.$file->id.'/download')->assertNotFound();
        $this->assertSame(0, MobileExpense::count(), 'An order is not a paid expense or a receipt.');
    }

    public function test_partial_purchase_does_not_mark_unordered_quantities_as_purchased(): void
    {
        $row = $this->createRequest();
        $partial = $this->order($row, ['order_lines' => [['request_line_id' => $row['lines'][0]['id'], 'quantity' => 4]]]);
        $this->assertSame('partially_ordered', $partial['status']);
        $this->assertSame(4.0, (float) $partial['lines'][0]['ordered_quantity']);
        $this->assertSame(6.0, (float) $partial['lines'][0]['remaining_to_order']);
        $this->postJson('/purchase-requests/'.$row['id'].'/action', [
            'action' => 'order', 'version' => $partial['version'], 'vendor' => 'Supplier', 'order_number' => 'SECOND-PO',
        ])->assertUnprocessable();
        $this->assertSame(1, PurchaseRequestOrder::count(), 'A second order must not silently borrow the first order evidence.');
        $this->getJson('/purchase-requests?desk=1&status=partially_ordered')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.id', $row['id']);
        $receipt = $this->receipt();
        $this->receive($partial, $receipt, 5)->assertUnprocessable();
        $this->receive($partial, $receipt, 4)->assertOk()->assertJsonPath('request.status', 'partial');
    }

    public function test_confirmed_receipts_support_partial_receiving_without_a_second_ledger(): void
    {
        $ordered = $this->order($this->createRequest());
        $receipt = $this->receipt();
        $partial = $this->receive($ordered, $receipt, 4)->assertOk()->assertJsonPath('request.status', 'partial')->json('request');
        $complete = $this->receive($partial, $receipt, 6)->assertOk()->assertJsonPath('request.status', 'received')->json('request');
        $this->assertEquals(10, $complete['lines'][0]['received_quantity']);
        $this->assertSame(1, MaterialReceipt::count());
        $this->assertEquals(10, PurchaseReceiptAllocation::sum('quantity'));
        $this->assertSame(0, MobileExpense::count());
        $receipt->forceFill(['status' => 'draft', 'confirmed_at' => null])->save();
        $this->getJson('/purchase-requests/'.$ordered['id'])->assertOk()->assertJsonPath('request.status', 'ordered')->assertJsonPath('request.lines.0.received_quantity', 0);
    }

    public function test_ten_requested_six_received_four_remaining_posts_one_actual_cost_to_explicit_wbs(): void
    {
        $project = Project::create(['company_id' => $this->company->id, 'site_id' => $this->site->id, 'project_code' => 'PURCHASE-WBS', 'name' => 'Synthetic project', 'construction_type' => 'mechanical']);
        $wbs = WbsItem::create(['site_id' => $this->site->id, 'project_code' => $project->project_code, 'wbs_code' => 'PIPE-01', 'level' => WbsItem::LEVEL_SUBTASK, 'name' => 'Pipe installation', 'progress' => 0]);
        $request = $this->createRequest(['lines' => [['name' => 'Reducer', 'quantity' => 10, 'unit' => 'EA', 'wbs_item_id' => $wbs->id]]]);
        $this->assertSame($wbs->id, $request['lines'][0]['wbs_item_id']);
        $this->getJson('/purchase-requests')->assertOk()->assertJsonPath('wbs_choices.0.id', $wbs->id);
        $ordered = $this->order($request);
        $receiving = app(MaterialReceiptService::class);
        $saved = $receiving->save(['site_id' => $this->site->id, 'received_on' => '2026-12-05', 'vendor' => 'Supplier', 'lines' => [['name' => 'Reducer', 'quantity' => 6, 'unit' => 'EA', 'unit_price' => 5]]]);
        $this->assertTrue($saved['success']);
        $this->assertTrue($receiving->confirm($saved['id'])['success']);
        $receipt = MaterialReceipt::findOrFail($saved['id']);
        $partial = $this->receive($ordered, $receipt, 6)->assertOk()->json('request');
        $this->assertSame('partial', $partial['status']);
        $this->assertSame(6.0, (float) $partial['lines'][0]['received_quantity']);
        $this->assertSame(4.0, (float) $partial['lines'][0]['remaining_to_receive']);
        app(MaterialReceiptExpenseConnector::class)->sync($receipt);
        $this->assertDatabaseCount('mobile_expenses', 1);
        $expense = MobileExpense::firstOrFail();
        $this->assertSame('pending', $expense->status);
        $this->assertSame(30.0, (float) $expense->amount, 'Use actual six received at $5, not the $125.50 order.');
        $this->assertSame($project->id, $expense->project_id);
        $this->assertSame('PIPE-01', $expense->wbs_code);
        $this->assertTrue($expense->ocr_data['wbs_attribution']['complete']);
        $this->assertSame(0, $wbs->fresh()->progress, 'Material arrival is not installed construction progress.');
        $last = $receiving->save(['site_id' => $this->site->id, 'received_on' => '2026-12-06', 'vendor' => 'Supplier', 'lines' => [['name' => 'Reducer', 'quantity' => 4, 'unit' => 'EA', 'unit_price' => 5]]]);
        $this->assertTrue($receiving->confirm($last['id'])['success']);
        $complete = $this->receive($partial, MaterialReceipt::findOrFail($last['id']), 4)->assertOk()->json('request');
        $this->assertSame('received', $complete['status']);
        $this->assertSame(0.0, (float) $complete['lines'][0]['remaining_to_receive']);
        $this->assertSame(2, MobileExpense::where('status', 'pending')->count(), 'Each physical delivery remains a separate review draft.');
        $this->assertSame(50.0, (float) MobileExpense::where('project_id', $project->id)->where('wbs_code', 'PIPE-01')->sum('amount'));
        $this->assertSame(0, $wbs->fresh()->progress);
    }

    public function test_purchase_wbs_rejects_a_foreign_site_even_when_id_is_known(): void
    {
        $project = Project::create(['company_id' => $this->company->id, 'site_id' => $this->otherSite->id, 'project_code' => 'FOREIGN-WBS', 'name' => 'Other project', 'construction_type' => 'mechanical']);
        $wbs = WbsItem::create(['site_id' => $this->otherSite->id, 'project_code' => $project->project_code, 'wbs_code' => 'OTHER-01', 'level' => WbsItem::LEVEL_SUBTASK, 'name' => 'Other work']);
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests', $this->payload(['lines' => [['name' => 'Reducer', 'quantity' => 10, 'unit' => 'EA', 'wbs_item_id' => $wbs->id]]]))->assertUnprocessable();
        $this->getJson('/purchase-requests')->assertOk()->assertJsonCount(0, 'wbs_choices');
    }

    public function test_draft_other_site_and_reused_receipt_quantities_are_rejected(): void
    {
        $ordered = $this->order($this->createRequest());
        $draft = $this->receipt(extra: ['status' => 'draft']);
        $this->receive($ordered, $draft, 1)->assertUnprocessable();
        $foreign = $this->receipt(extra: ['site_id' => $this->otherSite->id]);
        $this->receive($ordered, $foreign, 1)->assertUnprocessable();
        $receipt = $this->receipt();
        $this->receive($ordered, $receipt, 10)->assertOk();
        $second = $this->order($this->createRequest());
        $this->receive($second, $receipt, 1)->assertUnprocessable();
        $this->assertEquals(10, PurchaseReceiptAllocation::sum('quantity'));
    }

    public function test_temporarily_reversed_receipt_cannot_create_double_fulfilment(): void
    {
        $ordered = $this->order($this->createRequest());
        $receipt = $this->receipt(4);
        $partial = $this->receive($ordered, $receipt, 4)->assertOk()->json('request');
        $receipt->update(['status' => 'draft']);
        $secondReceipt = $this->receipt(10);
        $this->receive($partial, $secondReceipt, 10)->assertUnprocessable();
        $this->assertEquals(4, PurchaseReceiptAllocation::sum('quantity'));
    }

    public function test_requester_can_only_clarify_own_requested_information(): void
    {
        $row = $this->createRequest();
        $needs = $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/action', [
            'action' => 'needs_info', 'version' => $row['version'], 'reason' => 'size',
        ])->assertOk()->json('request');
        $action = ['action' => 'clarify', 'version' => $needs['version'], 'note' => '3/4 inch copper sweat fitting'];
        $this->actingAsPurchaseUser($this->user())->postJson('/purchase-requests/'.$row['id'].'/action', $action)->assertNotFound();
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests/'.$row['id'].'/action', $action)->assertOk()->assertJsonPath('request.status', 'submitted');
        $this->assertSame(1, PurchaseRequestEvent::where('action', 'clarify')->count());
    }

    public function test_request_attachment_and_analysis_provenance_are_owner_scoped(): void
    {
        $path = 'purchase-analysis/'.$this->requester->id.'/drawing.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 drawing');
        $job = AiJob::create(['user_id' => $this->requester->id, 'company_id' => $this->company->id,
            'kind' => 'purchase_draft', 'status' => 'done', 'params' => ['site_id' => $this->site->id, 'mode' => 'request',
                'source' => ['disk' => 'local', 'path' => $path, 'name' => 'drawing.pdf', 'mime' => 'application/pdf']]]);
        $row = $this->createRequest(['analysis_job_id' => $job->id]);
        $this->assertCount(1, $row['attachments']);
        $this->assertArrayNotHasKey('path', $row['attachments'][0]);
        $this->get($row['attachments'][0]['download_url'])->assertOk();
        $this->actingAsPurchaseUser($this->user())->postJson('/purchase-requests', $this->payload(['analysis_job_id' => $job->id]))->assertUnprocessable();
        $this->assertSame(1, PurchaseRequest::count(), 'Invalid AI provenance must roll back the request.');
    }

    public function test_link_research_submits_to_room_with_source_provenance_without_creating_an_order(): void
    {
        $room = $this->purchaseRoom();
        $job = AiJob::create(['user_id' => $this->requester->id, 'kind' => 'purchase_draft', 'status' => 'done',
            'params' => ['site_id' => $this->site->id, 'mode' => 'link', 'product_url' => 'https://example.com/elbow'],
            'result' => ['engine' => 'gemini', 'sources' => [['url' => 'https://example.com/elbow']]]]);
        $row = $this->createRequest(['analysis_job_id' => $job->id, 'communication_room_id' => $room->id]);
        $this->assertSame('https://example.com/elbow', $row['lines'][0]['product_url']);
        $event = PurchaseRequestEvent::where('purchase_request_id', $row['id'])->where('action', 'submit')->firstOrFail();
        $this->assertSame($job->id, $event->data['analysis_job_id']);
        $this->assertNotEmpty(app(PurchaseRequestService::class)->roomCards([$row['id']], $room, $this->requester));
        $this->assertDatabaseCount('purchase_request_orders', 0);
        $this->actingAsPurchaseUser($this->user())->postJson('/purchase-requests', $this->payload(['analysis_job_id' => $job->id]))->assertUnprocessable();
        $this->assertDatabaseCount('purchase_requests', 1);
    }

    public function test_product_search_source_is_attached_after_requester_returns_to_the_completed_search(): void
    {
        $path = 'purchase-analysis/'.$this->requester->id.'/label.jpg';
        Storage::disk('local')->put($path, 'synthetic label');
        $job = AiJob::create(['user_id' => $this->requester->id, 'kind' => 'purchase_draft', 'status' => 'done',
            'params' => ['site_id' => $this->site->id, 'mode' => 'search',
                'source' => ['disk' => 'local', 'path' => $path, 'name' => 'label.jpg', 'mime' => 'image/jpeg']]]);
        $row = $this->createRequest(['analysis_job_id' => $job->id]);
        $this->assertCount(1, $row['attachments']);
        $this->assertSame('label.jpg', $row['attachments'][0]['name']);
        $this->actingAsPurchaseUser($this->user())->postJson('/purchase-requests', $this->payload(['analysis_job_id' => $job->id]))->assertUnprocessable();
        $this->assertDatabaseCount('purchase_requests', 1);
    }

    public function test_disguised_executable_and_foreign_order_attachment_are_rejected(): void
    {
        $row = $this->createRequest();
        $this->actingAsPurchaseUser($this->requester)->postJson('/purchase-requests/'.$row['id'].'/attachments', [
            'purpose' => 'request', 'file' => UploadedFile::fake()->createWithContent('proof.html', '<script>alert(1)</script>'),
        ])->assertUnprocessable();
        $this->postJson('/purchase-requests/'.$row['id'].'/attachments', [
            'purpose' => 'order', 'file' => UploadedFile::fake()->createWithContent('order.pdf', '%PDF-1.4'),
        ])->assertForbidden();
        $other = $this->evidence($this->createRequest());
        $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/action', [
            'action' => 'order', 'version' => $row['version'], 'vendor' => 'Supplier', 'order_number' => 'PO-X', 'evidence_id' => $other['attachments'][0]['id'],
        ])->assertUnprocessable();
    }

    public function test_quote_ai_cannot_confirm_order_but_verified_order_analysis_can_supply_evidence(): void
    {
        $row = $this->createRequest();
        $path = 'purchase-analysis/'.$this->buyer->id.'/quote.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 quote');
        $job = AiJob::create(['user_id' => $this->buyer->id, 'company_id' => $this->company->id,
            'kind' => 'purchase_draft', 'status' => 'done', 'result' => ['doc_kind' => 'quote'],
            'params' => ['site_id' => $this->site->id, 'mode' => 'order', 'source' => ['disk' => 'local', 'path' => $path, 'name' => 'quote.pdf', 'mime' => 'application/pdf']]]);
        $action = ['action' => 'order', 'version' => $row['version'], 'vendor' => 'Supplier', 'order_number' => 'PO-AI', 'analysis_job_id' => $job->id];
        $this->actingAsPurchaseUser($this->buyer)->postJson('/purchase-requests/'.$row['id'].'/action', $action)->assertUnprocessable();
        $this->assertSame(0, PurchaseRequestOrder::count());
        $this->assertSame(0, PurchaseRequestAttachment::count());
        $job->update(['result' => ['doc_kind' => 'order_confirmation']]);
        $this->postJson('/purchase-requests/'.$row['id'].'/action', $action)->assertOk()->assertJsonPath('request.status', 'ordered');
        $this->assertSame(1, PurchaseRequestAttachment::count());
    }

    public function test_order_links_vendor_master_and_cancel_requires_supplier_confirmation(): void
    {
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Supplier', 'status' => 'active']);
        $row = $this->order($this->createRequest());
        $this->assertSame($vendor->id, PurchaseRequestOrder::first()->vendor_id);
        $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'cancel', 'version' => $row['version'], 'reason' => 'no_longer_needed'])->assertUnprocessable();
        $this->postJson('/purchase-requests/'.$row['id'].'/action', ['action' => 'cancel', 'version' => $row['version'], 'reason' => 'supplier_cancelled'])->assertOk()->assertJsonPath('request.status', 'cancelled');
        $this->assertSame(1, PurchaseRequestOrder::count(), 'Cancelling never erases the original order evidence.');
        $this->assertSame(0, MobileExpense::count(), 'Cancellation does not claim a refund or a payment.');
    }

    public function test_an_old_pending_request_is_not_hidden_behind_recent_closed_rows(): void
    {
        $pending = $this->createRequest();
        PurchaseRequest::whereKey($pending['id'])->update(['updated_at' => now()->subMonth()]);
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = ['company_id' => $this->company->id, 'site_id' => $this->site->id,
                'requested_by_id' => $this->requester->id, 'request_key' => 'closed-'.$i, 'request_fingerprint' => hash('sha256', 'closed-'.$i),
                'status' => 'cancelled', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('purchase_requests')->insert($rows);
        $this->actingAsPurchaseUser($this->buyer)->getJson('/purchase-requests?desk=1')->assertOk()->assertJsonPath('rows.0.id', $pending['id'])->assertJsonPath('has_more', true);
        $this->getJson('/purchase-requests?desk=1&status=submitted')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.id', $pending['id']);
    }
}
