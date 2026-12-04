<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\Communication\CommunicationService;
use Illuminate\Http\Request;

final class SiteWorkspaceController extends Controller
{
    public function __invoke(Request $request, CommunicationService $communication, ?Site $site = null)
    {
        $user = $request->user();
        abort_unless($user && $user->account_status === 'active', 403);
        abort_if($site && ! $communication->sitesForUser($user)->whereKey($site->id)->exists(), 404);

        // Retired chooser bookmarks keep working without moving any records or AI history.
        return redirect()->route('communication.index', $site ? ['site_id' => $site->id] : [])
            ->header('Cache-Control', 'private, no-store');
    }
}
