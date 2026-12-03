<?php

namespace Tests\Feature;

use App\Models\BoqItem;
use App\Models\CommunicationMessage;
use App\Models\CommunicationMessageFile;
use App\Models\CommunicationRoom;
use App\Models\CommunicationRoomMember;
use App\Models\Company;
use App\Models\Employee;
use App\Models\IntelligentDocument;
use App\Models\MobileExpense;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Services\Communication\ChatKnowledgeTools;
use App\Services\Communication\CommunicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatKnowledgeToolsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Site $site;

    private CommunicationRoom $room;

    private User $owner;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->company = Company::create(['code' => 'KNOW', 'name' => 'Knowledge fixture', 'status' => 'active']);
        $this->site = Site::create(['company_id' => $this->company->id, 'code' => 'KNOW-SITE', 'name' => 'Site A', 'status' => 'active']);
        $this->room = CommunicationRoom::create(['company_id' => $this->company->id, 'site_id' => $this->site->id, 'type' => CommunicationRoom::TYPE_GROUP,
            'name' => 'Shared site group', 'status' => 'active']);
        $this->owner = $this->person('Owner', 'super_admin');
        $this->reader = $this->person('Reader', 'site_manager');
        app(CommunicationService::class)->addMember($this->room, $this->owner, 'owner');
        app(CommunicationService::class)->addMember($this->room, $this->reader);
    }

    private function person(string $name, string $role, ?Company $company = null, ?Site $site = null): User
    {
        $company ??= $this->company;
        $site ??= $this->site;
        $employee = Employee::create(['company_id' => $company->id, 'site_id' => $site->id, 'name' => $name, 'employment_status' => 'active']);

        return User::factory()->create(['employee_id' => $employee->id, 'account_status' => 'active', 'access_role' => $role,
            'access_scope' => 'company', 'allowed_company_id' => $company->id, 'allowed_site_id' => $site->id]);
    }

    private function message(string $body, array $extra = []): CommunicationMessage
    {
        return CommunicationMessage::create($extra + ['communication_room_id' => $this->room->id, 'company_id' => $this->company->id,
            'sender_user_id' => $this->owner->id, 'sender_employee_id' => $this->owner->employee_id,
            'kind' => CommunicationMessage::KIND_MESSAGE, 'body' => $body, 'status' => 'active']);
    }

    private function doc(string $title, array $extra = []): IntelligentDocument
    {
        return IntelligentDocument::create($extra + ['uuid' => (string) Str::uuid(), 'company_id' => $this->company->id, 'site_id' => $this->site->id,
            'owner_user_id' => $this->owner->id, 'source' => 'dropzone', 'access_level' => 'company', 'disk' => 'local',
            'file_path' => 'docs/'.Str::uuid().'.pdf', 'original_file_name' => $title.'.pdf', 'stored_file_name' => 'fixture.pdf',
            'mime_type' => 'application/pdf', 'extension' => 'pdf', 'file_size' => 100, 'sha256' => hash('sha256', $title),
            'title' => $title, 'document_type' => 'specification', 'confidentiality' => 'internal', 'status' => 'received', 'ai_status' => 'ready',
            'summary' => $title.' summary', 'search_text' => $title.' searchable', 'extracted_text' => $title.' source text']);
    }

    private function tools(?CommunicationMessage $question = null): ChatKnowledgeTools
    {
        $tools = app(ChatKnowledgeTools::class);
        $tools->context($this->room, $this->owner, $question ?: $this->message('@AI 어떤 자료가 있어?'));

        return $tools;
    }

    private function personalRoom(): CommunicationRoom
    {
        $previous = $this->room;
        $this->room = CommunicationRoom::create(['company_id' => $this->company->id, 'type' => 'assistant', 'scope' => 'self',
            'created_by_id' => $this->owner->id, 'name' => 'Personal AI', 'status' => 'active']);
        CommunicationRoomMember::create(['communication_room_id' => $this->room->id, 'user_id' => $this->owner->id,
            'employee_id' => $this->owner->employee_id, 'role' => 'owner', 'status' => 'active']);

        return $previous;
    }

    public function test_no_site_group_searches_only_company_common_documents_without_using_askers_private_site(): void
    {
        $this->room->update(['site_id' => null]);
        $second = Site::create(['company_id' => $this->company->id, 'code' => 'KNOW-B', 'name' => 'Site B', 'status' => 'active']);
        $firstDoc = $this->doc('Shared A');
        $secondDoc = $this->doc('Shared B', ['site_id' => $second->id]);
        $common = $this->doc('Company common technical guidance', ['site_id' => null]);
        $this->doc('Owner private secret', ['access_level' => 'private']);
        $foreign = Company::create(['code' => 'FOREIGN', 'name' => 'Foreign company']);
        $this->doc('Foreign mismatched site secret', ['company_id' => $foreign->id]);
        $inactive = Site::create(['company_id' => $this->company->id, 'code' => 'CLOSED', 'name' => 'Closed', 'status' => 'inactive']);
        $this->doc('Inactive site secret', ['site_id' => $inactive->id]);

        $tools = $this->tools();
        $result = $tools->execute('document_search', ['query' => ''], $this->room, $this->owner);
        $this->assertTrue($result['ok']);
        $this->assertSame([$common->id], array_column($result['items'], 'id'));
        $this->assertFalse($tools->execute('document_read', ['id' => $firstDoc->id], $this->room, $this->owner)['ok']);
        $this->assertFalse($tools->execute('document_read', ['id' => $secondDoc->id], $this->room, $this->owner)['ok']);
        $this->assertSame('company_common_shared_technical', $result['scope']['search_scope']);
        $this->assertStringNotContainsString('secret', json_encode($result));
        $this->assertTrue($tools->stillAuthorized($this->room, $this->owner));
        Http::assertNothingSent();
    }

    public function test_site_room_does_not_return_other_sites_even_to_superadmin(): void
    {
        $this->room->update(['site_id' => $this->site->id]);
        $other = Site::create(['company_id' => $this->company->id, 'code' => 'OTHER-SITE', 'name' => 'Other', 'status' => 'active']);
        $visible = $this->doc('Allowed');
        $hidden = $this->doc('Other site secret', ['site_id' => $other->id]);
        $tools = $this->tools();
        $this->assertSame([$visible->id], array_column($tools->execute('document_search', [], $this->room, $this->owner)['items'], 'id'));
        $this->assertFalse($tools->execute('document_read', ['id' => $hidden->id], $this->room, $this->owner)['ok']);
    }

    public function test_private_or_financial_document_cannot_be_revealed_by_reading_its_id_or_linking_it_to_a_file(): void
    {
        $private = $this->doc('PRIVATE SECRET', ['access_level' => 'private']);
        $mixed = $this->doc('Mixed specification', ['extracted_text' => 'Pipe size 2 inches. Unit price $123.45']);
        $message = $this->message('Uploaded file');
        CommunicationMessageFile::create(['communication_message_id' => $message->id, 'intelligent_document_id' => $private->id,
            'original_name' => 'attachment.pdf', 'disk' => 'local', 'path' => 'chat/attachment.pdf', 'kind' => 'document']);
        $tools = $this->tools();
        $this->assertFalse($tools->execute('document_read', ['id' => $private->id], $this->room, $this->owner)['ok']);
        $this->assertFalse($tools->execute('document_read', ['id' => $mixed->id], $this->room, $this->owner)['ok']);
        $file = $tools->execute('room_files', [], $this->room, $this->owner)['items'][0];
        $this->assertSame('contents_not_read', $file['analysis']);
        $this->assertArrayNotHasKey('document_id', $file);
        $this->assertStringNotContainsString('PRIVATE SECRET', json_encode($tools->sources()));
    }

    public function test_scope_authorized_nonmember_is_part_of_the_document_permission_intersection(): void
    {
        $this->room->update(['type' => CommunicationRoom::TYPE_SITE_CHAT, 'site_id' => $this->site->id]);
        $doc = $this->doc('Technical plan');
        $nonmember = $this->person('Scoped reader', 'admin');
        $nonmember->forceFill(['job_role' => 'office', 'job_site_ids' => [$this->site->id], 'job_permissions' => ['messages' => ['view']]])->save();
        $this->assertTrue(app(CommunicationService::class)->canAccessRoom($nonmember->fresh(), $this->room));
        $tools = $this->tools();
        $this->assertFalse($tools->execute('document_read', ['id' => $doc->id], $this->room, $this->owner)['ok']);
    }

    public function test_unknown_or_inactive_member_blocks_erp_but_room_files_and_human_conversation_still_work(): void
    {
        $unlinked = Employee::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'name' => 'No account identity', 'employment_status' => 'active']);
        CommunicationRoomMember::create(['communication_room_id' => $this->room->id, 'employee_id' => $unlinked->id, 'status' => 'active']);
        $message = $this->message('Shared conversation about tomorrow');
        $file = CommunicationMessageFile::create(['communication_message_id' => $message->id, 'original_name' => 'site-photo.jpg',
            'disk' => 'local', 'path' => 'chat/photo.jpg', 'kind' => 'image', 'mime_type' => 'image/jpeg']);
        $this->doc('Technical plan');
        $tools = $this->tools();
        $this->assertFalse($tools->execute('document_search', [], $this->room, $this->owner)['ok']);
        $files = $tools->execute('room_files', [], $this->room, $this->owner);
        $this->assertTrue($files['ok']);
        $this->assertSame($file->id, $files['items'][0]['id']);
        $this->assertSame('contents_not_read', $files['items'][0]['analysis']);
        $history = $tools->execute('room_history', ['query' => 'tomorrow'], $this->room, $this->owner);
        $this->assertSame([$message->id], array_column($history['items'], 'id'));
        Http::assertNothingSent();
    }

    public function test_changed_job_permissions_membership_and_account_status_invalidate_a_turn(): void
    {
        $doc = $this->doc('Technical plan');
        $this->reader->forceFill(['access_role' => 'admin', 'job_role' => 'office', 'job_site_ids' => [$this->site->id],
            'job_permissions' => ['documents' => ['view'], 'messages' => ['view']]])->save();
        $tools = $this->tools();
        $this->assertTrue($tools->execute('document_read', ['id' => $doc->id], $this->room, $this->owner)['ok']);
        $this->reader->forceFill(['job_permissions' => ['messages' => ['view']]])->save();
        $this->assertFalse($tools->stillAuthorized($this->room, $this->owner));

        $tools = $this->tools();
        CommunicationRoomMember::where('communication_room_id', $this->room->id)->where('user_id', $this->reader->id)->update(['status' => 'removed']);
        $this->assertFalse($tools->stillAuthorized($this->room, $this->owner));
        $tools = $this->tools();
        $this->owner->update(['account_status' => 'suspended']);
        $this->assertFalse($tools->stillAuthorized($this->room, $this->owner));
    }

    public function test_suspended_member_is_not_silently_dropped_to_expand_shared_document_access(): void
    {
        $this->reader->update(['account_status' => 'suspended']);
        $this->doc('Technical plan');
        $this->assertFalse($this->tools()->execute('document_search', [], $this->room, $this->owner)['ok']);
    }

    public function test_foreign_company_member_fails_closed_even_when_invited_to_the_same_room(): void
    {
        $foreign = Company::create(['code' => 'EXT', 'name' => 'External']);
        $user = $this->person('External vendor', 'vendor_admin', $foreign);
        CommunicationRoomMember::create(['communication_room_id' => $this->room->id, 'user_id' => $user->id, 'employee_id' => $user->employee_id, 'status' => 'active']);
        $this->doc('Internal shared plan');
        $this->assertFalse($this->tools()->execute('document_search', [], $this->room, $this->owner)['ok']);
    }

    public function test_source_change_or_deletion_prevents_publishing_already_read_content(): void
    {
        $doc = $this->doc('Approved drawing');
        $tools = $this->tools();
        $this->assertTrue($tools->execute('document_read', ['id' => $doc->id], $this->room, $this->owner)['ok']);
        $doc->update(['access_level' => 'private']);
        $this->assertFalse($tools->stillAuthorized($this->room, $this->owner));
        $doc->update(['access_level' => 'company']);
        $tools = $this->tools();
        $tools->execute('document_read', ['id' => $doc->id], $this->room, $this->owner);
        $doc->update(['extracted_text' => 'Corrected source text']);
        $this->assertFalse($tools->stillAuthorized($this->room, $this->owner));
    }

    public function test_room_files_have_authorized_links_no_guessed_analysis_and_ignore_removed_messages(): void
    {
        $doc = $this->doc('photo.jpg');
        $plain = $this->message('File record');
        $sameName = CommunicationMessageFile::create(['communication_message_id' => $plain->id, 'original_name' => 'photo.jpg',
            'disk' => 'local', 'path' => 'chat/photo.jpg', 'kind' => 'image']);
        $linked = CommunicationMessageFile::create(['communication_message_id' => $plain->id, 'original_name' => 'linked.pdf',
            'intelligent_document_id' => $doc->id, 'disk' => 'local', 'path' => 'chat/linked.pdf', 'kind' => 'document']);
        $removed = $this->message('Removed attachment', ['removed_at' => now()]);
        CommunicationMessageFile::create(['communication_message_id' => $removed->id, 'original_name' => 'removed-secret.pdf', 'kind' => 'document']);
        $tools = $this->tools();
        $result = $tools->execute('room_files', [], $this->room, $this->owner);
        $items = collect($result['items'])->keyBy('id');
        $this->assertCount(2, $items);
        $this->assertSame('contents_not_read', $items[$sameName->id]['analysis']);
        $this->assertSame($doc->id, $items[$linked->id]['document_id']);
        $this->assertSame(route('communication.file', [$this->room, $sameName], false), collect($result['sources'])->firstWhere('id', 'file:'.$sameName->id)['url']);
        $plain->update(['removed_at' => now()]);
        $this->assertFalse($tools->stillAuthorized($this->room, $this->owner));
    }

    public function test_history_excludes_removed_financial_old_bot_and_other_room_content(): void
    {
        $safe = $this->message('Tomorrow install the blue panels');
        $this->message('Employee salary is $5000');
        $this->message('Removed secret', ['removed_at' => now()]);
        $this->message('Private old AI excerpt', ['kind' => CommunicationMessage::KIND_SYSTEM, 'sender_user_id' => null, 'sender_employee_id' => null,
            'payload' => ['bot' => 'site_assistant']]);
        $other = CommunicationRoom::create(['company_id' => $this->company->id, 'type' => CommunicationRoom::TYPE_GROUP, 'name' => 'Other', 'status' => 'active']);
        $this->message('Other room secret', ['communication_room_id' => $other->id]);
        $tools = $this->tools();
        $result = $tools->execute('room_history', [], $this->room, $this->owner);
        $this->assertSame([$safe->id], array_column($result['items'], 'id'));
        $this->assertStringNotContainsString('secret', json_encode($result));
    }

    public function test_new_ai_answer_requires_unchanged_audience_and_reauthorized_source_versions(): void
    {
        $doc = $this->doc('Technical drawing');
        $question = $this->message('@AI draw summary');
        $tools = app(ChatKnowledgeTools::class);
        $context = $tools->context($this->room, $this->owner, $question);
        $result = $tools->execute('document_read', ['id' => $doc->id], $this->room, $this->owner);
        $this->assertTrue($result['ok']);
        $reply = $this->message('A safe summary from a shared drawing', ['kind' => CommunicationMessage::KIND_SYSTEM,
            'sender_user_id' => null, 'sender_employee_id' => null,
            'payload' => ['assistant_provider' => 'openai', 'audience' => $context['audience'], 'sources' => $result['sources']]]);
        $nextQuestion = $this->message('@AI elaborate');
        $next = $tools->context($this->room, $this->owner, $nextQuestion);
        $this->assertContains($reply->id, array_column($next['history']['items'], 'id'));
        $doc->update(['access_level' => 'private']);
        $next = $tools->context($this->room, $this->owner, $nextQuestion);
        $this->assertNotContains($reply->id, array_column($next['history']['items'], 'id'));
        $this->assertStringNotContainsString('safe summary', json_encode($next));
    }

    public function test_tools_are_bounded_deduplicate_documents_reset_provenance_and_never_call_an_external_provider(): void
    {
        $doc = $this->doc('Same content');
        $copy = $this->doc('Same content copy', ['sha256' => $doc->sha256, 'owner_user_id' => $this->reader->id]);
        $tools = $this->tools();
        $result = $tools->execute('document_search', ['query' => '', 'limit' => 1000000], $this->room, $this->owner);
        $this->assertCount(1, $result['items']);
        $this->assertSame($copy->id, $result['items'][0]['id']);
        $this->assertNotEmpty($tools->sources());
        $question = $this->message('@AI new question');
        $tools->context($this->room, $this->owner, $question);
        $this->assertNotContains('doc:'.$copy->id, array_column($tools->sources(), 'id'));
        $this->assertFalse($tools->execute('delete_document', ['id' => $doc->id], $this->room, $this->owner)['ok']);
        $this->assertDatabaseHas('intelligent_documents', ['id' => $doc->id]);
        Http::assertNothingSent();
    }

    public function test_technical_erp_lookup_is_read_only_site_scoped_and_never_exposes_money(): void
    {
        $this->room->update(['site_id' => $this->site->id]);
        $wbs = WbsItem::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'project_code' => 'KNOW', 'wbs_code' => 'A1', 'name' => 'Pipe installation', 'progress' => 62]);
        $tools = $this->tools();
        $result = $tools->execute('erp_lookup', ['question' => '공정 진행률'], $this->room, $this->owner);
        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('62', json_encode($result['facts']));
        $this->assertFalse($tools->execute('erp_lookup', ['question' => '급여 얼마야'], $this->room, $this->owner)['ok']);
        $this->assertDatabaseCount('wbs_items', 1);
        $this->assertDatabaseHas('wbs_items', ['wbs_code' => 'A1', 'progress' => 62]);
        $this->assertTrue($tools->stillAuthorized($this->room, $this->owner));
        $wbs->update(['progress' => 63]);
        $this->assertFalse($tools->stillAuthorized($this->room, $this->owner));
        Http::assertNothingSent();
    }

    public function test_all_admin_audience_still_cannot_publish_restricted_or_financial_documents(): void
    {
        $this->reader->update(['access_role' => 'admin']);
        $visible = $this->doc('Shared safe guide');
        $this->doc('Restricted technical source', ['confidentiality' => 'restricted']);
        $this->doc('Confidential technical source', ['confidentiality' => 'confidential']);
        $this->doc('Mixed source', ['extracted_text' => 'Install pipe. Unit price USD 120.']);
        $result = $this->tools()->execute('document_search', [], $this->room, $this->owner);
        $this->assertSame([$visible->id], array_column($result['items'], 'id'));
    }

    public function test_document_search_covers_older_sources_before_paging_and_reports_authorized_match_count(): void
    {
        $old = $this->doc('Historic pipe procedure');
        $rows = [];
        for ($i = 0; $i < 305; $i++) {
            $row = $old->getAttributes();
            unset($row['id']);
            $row['uuid'] = (string) Str::uuid();
            $row['sha256'] = hash('sha256', 'newer fixture '.$i);
            $row['title'] = $row['original_file_name'] = 'Newer plan '.$i;
            $row['summary'] = $row['search_text'] = $row['extracted_text'] = 'Standard installation guide';
            $rows[] = $row;
        }
        DB::table('intelligent_documents')->insert($rows);
        $tools = $this->tools();
        $result = $tools->execute('document_search', ['query' => 'Historic'], $this->room, $this->owner);
        $this->assertSame([$old->id], array_column($result['items'], 'id'));
        $this->assertSame(1, $result['total_matches']);
        $all = $tools->execute('document_search', ['query' => '', 'limit' => 2, 'page' => 2], $this->room, $this->owner);
        $this->assertSame(306, $all['total_matches']);
        $this->assertCount(2, $all['items']);
        $this->assertTrue($all['has_more']);
        $this->assertSame('all_authorized_analyzed_shared_documents', $all['coverage']);
    }

    public function test_personal_assistant_searches_all_authorized_sites_and_own_private_documents_but_not_other_owners_or_companies(): void
    {
        $this->personalRoom();
        $second = Site::create(['company_id' => $this->company->id, 'code' => 'PRIVATE-B', 'name' => 'Site B', 'status' => 'active']);
        $own = $this->doc('Own private record', ['access_level' => 'private', 'confidentiality' => 'confidential', 'document_type' => 'contract']);
        $invoice = $this->doc('Own invoice', ['access_level' => 'private', 'document_type' => 'invoice', 'extracted_text' => 'Invoice total USD 700']);
        $otherSite = $this->doc('Other authorized site', ['site_id' => $second->id]);
        $otherOwner = $this->doc('Other persons private secret', ['access_level' => 'private', 'owner_user_id' => $this->reader->id]);
        $foreign = Company::create(['code' => 'P-FOREIGN', 'name' => 'Foreign']);
        $otherCompany = $this->doc('Cross company secret', ['company_id' => $foreign->id]);
        $tools = $this->tools();
        $result = $tools->execute('document_search', [], $this->room, $this->owner);
        $this->assertEqualsCanonicalizing([$own->id, $invoice->id, $otherSite->id], array_column($result['items'], 'id'));
        $this->assertTrue($result['scope']['personal']);
        $this->assertTrue($result['scope']['financial_available']);
        $this->assertEqualsCanonicalizing([$this->site->id, $second->id], array_column($result['scope']['permitted_sites'], 'id'));
        $this->assertTrue($tools->execute('document_read', ['id' => $invoice->id], $this->room, $this->owner)['ok']);
        $this->assertFalse($tools->execute('document_read', ['id' => $otherOwner->id], $this->room, $this->owner)['ok']);
        $this->assertFalse($tools->execute('document_read', ['id' => $otherCompany->id], $this->room, $this->owner)['ok']);
        $this->assertTrue($tools->stillAuthorized($this->room, $this->owner));
        Http::assertNothingSent();
    }

    public function test_personal_pending_file_is_searchable_metadata_but_is_never_claimed_as_read_or_analyzed(): void
    {
        $this->personalRoom();
        $pending = $this->doc('Unprocessed site photo', ['ai_status' => 'pending', 'document_type' => 'other',
            'summary' => 'STALE NOT ANALYZED', 'extracted_text' => 'DO NOT READ THIS UNCONFIRMED CONTENT']);
        $tools = $this->tools();
        $result = $tools->execute('document_search', ['query' => 'Unprocessed'], $this->room, $this->owner);
        $this->assertSame($pending->id, $result['items'][0]['id']);
        $this->assertFalse($result['items'][0]['content_available']);
        $this->assertSame('', $result['items'][0]['excerpt']);
        $read = $tools->execute('document_read', ['id' => $pending->id], $this->room, $this->owner);
        $this->assertTrue($read['ok']);
        $this->assertFalse($read['content_available']);
        $this->assertSame('', $read['content']);
        $this->assertStringNotContainsString('UNCONFIRMED', json_encode($read));
        $this->assertTrue($tools->stillAuthorized($this->room, $this->owner));
        Http::assertNothingSent();
    }

    public function test_personal_document_read_can_find_an_exact_excerpt_beyond_the_first_fourteen_thousand_characters(): void
    {
        $this->personalRoom();
        $doc = $this->doc('Long installation manual', ['extracted_text' => str_repeat('Introduction. ', 2500).'SPECIAL ANCHOR TORQUE section says 42 Nm.'.str_repeat(' Appendix.', 1000)]);
        $read = $this->tools()->execute('document_read', ['id' => $doc->id, 'query' => 'SPECIAL ANCHOR TORQUE'], $this->room, $this->owner);
        $this->assertStringContainsString('42 Nm', $read['content']);
        $this->assertGreaterThan(14000, $read['excerpts'][0]['offset']);
        $this->assertTrue($read['truncated']);
    }

    public function test_personal_financial_and_job_document_permissions_remain_enforced(): void
    {
        $this->personalRoom();
        $this->owner->update(['access_role' => 'site_manager']);
        $own = $this->doc('Own private technical guide', ['access_level' => 'private']);
        $money = $this->doc('Invoice total USD 900', ['document_type' => 'invoice']);
        $tools = $this->tools();
        $result = $tools->execute('document_search', [], $this->room, $this->owner);
        $this->assertSame([$own->id], array_column($result['items'], 'id'));
        $this->assertFalse($result['scope']['financial_available']);
        $this->assertFalse($tools->execute('document_read', ['id' => $money->id], $this->room, $this->owner)['ok']);
        $this->owner->forceFill(['access_role' => 'admin', 'job_role' => 'office', 'job_site_ids' => [$this->site->id],
            'job_permissions' => ['messages' => ['view']]])->save();
        $this->assertFalse($tools->stillAuthorized($this->room, $this->owner));
        $tools = $this->tools();
        $this->assertFalse($tools->execute('document_read', ['id' => $own->id], $this->room, $this->owner)['ok']);
    }

    public function test_personal_financial_erp_uses_existing_permissions_and_restores_auth_context(): void
    {
        $this->personalRoom();
        MobileExpense::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'employee_id' => $this->owner->employee_id, 'payment_type' => 'personal', 'category' => 'material',
            'description' => 'Fixture expense', 'expense_date' => now()->toDateString(), 'amount' => 120, 'status' => 'submitted']);
        $tools = $this->tools();
        $result = $tools->execute('erp_lookup', ['question' => '경비 지출', 'site_id' => $this->site->id], $this->room, $this->owner);
        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('120', json_encode($result['facts']));
        $this->assertNull(auth()->user());
        $this->assertTrue($tools->stillAuthorized($this->room, $this->owner));
        $this->owner->update(['access_role' => 'site_manager']);
        $tools = $this->tools();
        $this->assertFalse($tools->execute('erp_lookup', ['question' => '경비 지출', 'site_id' => $this->site->id], $this->room, $this->owner)['ok']);
        Http::assertNothingSent();
    }

    public function test_personal_erp_does_not_leak_boq_derived_from_another_persons_private_document(): void
    {
        $this->personalRoom();
        $secret = $this->doc('Others private original', ['owner_user_id' => $this->reader->id, 'access_level' => 'private']);
        BoqItem::create(['company_id' => $this->company->id, 'site_id' => $this->site->id,
            'seq' => 1, 'discipline_code' => '06', 'discipline' => '배관', 'name_kr' => 'Secret pipe',
            'unit' => 'LF', 'qty' => 77, 'unit_price' => 10, 'source_document_id' => $secret->id]);
        $result = $this->tools()->execute('erp_lookup', ['question' => '배관 수량', 'site_id' => $this->site->id], $this->room, $this->owner);
        $this->assertFalse($result['ok']);
        $this->assertArrayNotHasKey('facts', $result);
        $this->assertSame([], $result['sources']);
        $this->assertStringNotContainsString('77', json_encode($result, JSON_UNESCAPED_UNICODE));
    }

    public function test_personal_conversation_search_only_returns_authorized_active_company_human_messages_and_rechecks_origin_access(): void
    {
        $parent = $this->message('Which panels should we order?');
        $match = $this->message('Use blue panels tomorrow', ['parent_id' => $parent->id]);
        $this->message('Deleted blue panels secret', ['removed_at' => now()]);
        $this->message('AI blue panels secret', ['kind' => CommunicationMessage::KIND_SYSTEM]);
        $origin = $this->personalRoom();
        $hidden = CommunicationRoom::create(['company_id' => $this->company->id, 'type' => 'group', 'name' => 'Uninvited room', 'status' => 'active']);
        $this->message('Hidden blue panels secret', ['communication_room_id' => $hidden->id]);
        $tools = $this->tools();
        $result = $tools->execute('conversation_search', ['query' => 'blue panels'], $this->room, $this->owner);
        $this->assertTrue($result['ok']);
        $this->assertSame([$match->id], array_column($result['items'], 'id'));
        $this->assertSame($parent->id, $result['items'][0]['reply_to']['id']);
        $this->assertSame(1, $result['total_matches']);
        $this->assertStringContainsString('/messages/'.$origin->id, $result['sources'][0]['url']);
        $this->assertTrue($tools->stillAuthorized($this->room, $this->owner));
        CommunicationRoomMember::where('communication_room_id', $origin->id)->where('user_id', $this->owner->id)->update(['status' => 'removed']);
        $this->assertFalse($tools->stillAuthorized($this->room, $this->owner));
    }

    public function test_shared_room_cannot_use_cross_room_conversation_search(): void
    {
        $this->assertFalse($this->tools()->execute('conversation_search', ['query' => 'panels'], $this->room, $this->owner)['ok']);
    }
}
