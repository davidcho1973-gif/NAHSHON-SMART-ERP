<?php

namespace App\Http\Controllers;

use App\Models\CommunicationRoom;
use App\Models\Site;
use App\Models\User;
use App\Services\Communication\CommunicationService;
use App\Support\AiAssistantBudget;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ChatPersonalAssistantController extends Controller
{
    public function __invoke(Request $request, CommunicationService $communication, AiAssistantBudget $budget, ?Site $site = null): View
    {
        abort_if($site !== null && (! $site instanceof Site || ! $communication->sitesForUser($request->user())->whereKey($site->id)->exists()), 403);
        $room = DB::transaction(function () use ($request, $communication, $budget, $site): CommunicationRoom {
            // Concurrent icon taps serialize on the owner, with dm_key as the database uniqueness guard.
            $actor = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $actor->load('employee');
            $companyId = $site?->company_id ?: $budget->companyId($actor);
            abort_unless($companyId, 403, __('AI를 사용할 회사 또는 계정 권한을 확인할 수 없습니다.'));

            $room = CommunicationRoom::query()->firstOrCreate(
                ['dm_key' => 'assistant:'.$companyId.':'.$actor->id.($site ? ':site:'.$site->id : '')],
                ['type' => CommunicationRoom::TYPE_ASSISTANT, 'company_id' => $companyId,
                    'site_id' => $site?->id, 'team_id' => null, 'created_by_id' => $actor->id,
                    'scope' => 'personal', 'name' => '나손 AI', 'status' => 'active', 'is_read_only' => false],
            );

            // Never repurpose a different room or silently restore an archived conversation.
            abort_unless($room->type === CommunicationRoom::TYPE_ASSISTANT
                && $room->dm_key === 'assistant:'.$companyId.':'.$actor->id.($site ? ':site:'.$site->id : '')
                && (int) $room->site_id === (int) $site?->id && $room->team_id === null
                && $communication->canAccessRoom($actor, $room), 403);
            $communication->addMember($room, $actor, 'owner');

            return $room;
        });

        return app(CommunicationController::class)->show($request, $room);
    }
}
