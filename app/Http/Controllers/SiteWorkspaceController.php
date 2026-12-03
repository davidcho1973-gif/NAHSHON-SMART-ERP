<?php

namespace App\Http\Controllers;

use App\Models\IntelligentDocument;
use App\Models\Site;
use App\Services\Admin\BillingAdminService;
use App\Services\Communication\CommunicationService;
use App\Support\JobAccess;
use App\Support\PurchaseAccess;
use Illuminate\Http\Request;

final class SiteWorkspaceController extends Controller
{
    public function __invoke(Request $request, CommunicationService $communication, ?Site $site = null)
    {
        $user = $request->user();
        abort_unless($user && $user->account_status === 'active', 403);
        $sites = $communication->sitesForUser($user)->orderBy('code')->get();
        abort_if($site && ! $sites->contains('id', $site->id), 404);
        $canDocuments = in_array($user->access_role, ['super_admin', 'admin', 'hr_manager', 'site_manager', 'safety_manager', 'payroll'], true)
            && (! JobAccess::managed($user) || JobAccess::can($user, 'documents'));
        $canBilling = app(BillingAdminService::class)->canView($user);
        $canPurchase = PurchaseAccess::canRequest($user) && (! $site || PurchaseAccess::canUseSite($user, $site));
        $roomCounts = $communication->roomQueryForUser($user)->whereNotNull('site_id')->where('type', '!=', 'assistant')
            ->selectRaw('site_id, count(*) as total')->groupBy('site_id')->pluck('total', 'site_id');
        $documentCounts = $canDocuments ? IntelligentDocument::query()->visibleTo($user)
            ->whereIn('site_id', $sites->modelKeys())->whereNotIn('status', ['deleted', 'archived'])
            ->selectRaw('site_id, count(*) as total')->groupBy('site_id')->pluck('total', 'site_id') : collect();

        return response()->view('communication.sites', compact('user', 'sites', 'site', 'canDocuments', 'canBilling', 'canPurchase', 'roomCounts', 'documentCounts'))
            ->header('Cache-Control', 'private, no-store');
    }
}
