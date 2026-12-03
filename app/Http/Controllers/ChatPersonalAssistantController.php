<?php

namespace App\Http\Controllers;

use App\Models\CommunicationRoom;
use App\Models\User;
use App\Services\Communication\CommunicationService;
use App\Support\AiAssistantBudget;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ChatPersonalAssistantController extends Controller
{
    public function __invoke(Request $request, CommunicationService $communication, AiAssistantBudget $budget): RedirectResponse
    {
        $room = DB::transaction(function () use ($request, $communication, $budget): CommunicationRoom {
            // Concurrent icon taps serialize on the owner, with dm_key as the database uniqueness guard.
            $actor = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $actor->load('employee');
            $companyId = $budget->companyId($actor);
            abort_unless($companyId, 403, __('AI를 사용할 회사 또는 계정 권한을 확인할 수 없습니다.'));

            $room = CommunicationRoom::query()->firstOrCreate(
                ['dm_key' => 'assistant:'.$companyId.':'.$actor->id],
                ['type' => CommunicationRoom::TYPE_ASSISTANT, 'company_id' => $companyId,
                    'site_id' => null, 'team_id' => null, 'created_by_id' => $actor->id,
                    'scope' => 'personal', 'name' => '나손 AI', 'status' => 'active', 'is_read_only' => false],
            );

            // Never repurpose a different room or silently restore an archived conversation.
            abort_unless($room->type === CommunicationRoom::TYPE_ASSISTANT
                && $room->dm_key === 'assistant:'.$companyId.':'.$actor->id
                && $room->site_id === null && $room->team_id === null
                && $communication->canAccessRoom($actor, $room), 403);
            $communication->addMember($room, $actor, 'owner');

            return $room;
        });

        return redirect()->route('communication.show', ['room' => $room]);
    }
}
