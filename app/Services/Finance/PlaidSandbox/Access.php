<?php

namespace App\Services\Finance\PlaidSandbox;

use App\Models\Project;
use App\Models\Site;
use App\Services\Auth\EmailPasswordAuthService;
use App\Services\Finance\ExpenseReviewService;
use App\Support\AccessPolicy;
use App\Support\AiInformationAccess;
use App\Support\JobAccess;
use App\Support\WorkerDeviceSession;
use Illuminate\Http\Request;

final class Access
{
    public static function enabled(): bool
    {
        if (! app()->environment('local', 'testing') || config('plaid-sandbox.enabled') !== true) {
            return false;
        }

        $db = config('database.connections.'.config('database.default'));

        return ($db['driver'] ?? '') === 'pgsql'
            && empty($db['url']) && empty($db['read']) && empty($db['write'])
            && in_array($db['host'] ?? '', ['localhost', '127.0.0.1', '::1'], true)
            && str_ends_with((string) ($db['database'] ?? ''), '_test');
    }

    public static function allowed(Request $request): bool
    {
        $actor = $request->user();

        return self::enabled() && $actor
            && app(ExpenseReviewService::class)->canReview($actor)
            && (! JobAccess::managed($actor) || $actor->access_role === 'super_admin')
            && EmailPasswordAuthService::hasStrongAuthentication($request, $actor)
            && ! WorkerDeviceSession::isDeviceOnly($request);
    }

    /** A Sandbox account is bound on the server to exactly one site and project bucket. */
    public static function scope(Request $request): array
    {
        abort_unless(self::enabled(), 404);
        abort_unless(self::allowed($request), 403);

        $siteId = self::id(config('plaid-sandbox.site_id'));
        $site = Site::query()->where('status', 'active')->find($siteId);
        abort_unless($site && $site->company_id
            && AccessPolicy::canSeeCompany($request->user(), $site->company_id)
            && AiInformationAccess::canUseSite($request->user(), $site), 403);

        $project = config('plaid-sandbox.project_id');
        if ($project === null || $project === '') {
            return [$site, null];
        }

        $project = Project::query()->where('company_id', $site->company_id)
            ->where('site_id', $site->id)->find(self::id($project));
        abort_unless($project, 403);

        return [$site, $project];
    }

    private static function id(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_unless($id && ! is_bool($value), 422, '시험 현장과 프로젝트 설정을 확인하세요.');

        return $id;
    }
}
