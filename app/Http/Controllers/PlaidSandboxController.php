<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Site;
use App\Services\Finance\PlaidSandbox\Access;
use App\Services\Finance\PlaidSandbox\Client;
use App\Services\Finance\PlaidSandbox\ReceiptMatcher;
use App\Services\Finance\PlaidSandbox\Scenario;
use App\Services\Finance\PlaidSandbox\Transactions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

final class PlaidSandboxController extends Controller
{
    public function index(Request $request, ReceiptMatcher $matcher): Response
    {
        [$site, $project] = Access::scope($request);
        $snapshot = $request->session()->get($this->key($request, $site, $project));
        $transactions = $snapshot['rows'] ?? Transactions::snapshot(Scenario::offline());

        return response()->view('mobile-expense.plaid-sandbox', [
            'site' => $site, 'project' => $project,
            'fetched' => $snapshot['fetched'] ?? null,
            'configured' => filled(config('plaid-sandbox.client_id')) && filled(config('plaid-sandbox.secret')),
            'report' => $matcher->compare($site, $project, $transactions),
        ])->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie');
    }

    public function refresh(Request $request, Client $client): RedirectResponse
    {
        [$site, $project] = Access::scope($request);
        $key = $this->key($request, $site, $project);
        $request->validate(['source' => 'required|in:sandbox,offline']);
        $back = redirect()->route('plaid-sandbox.index');
        if ($request->input('source') === 'offline') {
            $request->session()->forget($key);

            return $back;
        }

        try {
            $rows = Transactions::snapshot($client->fetch());
        } catch (RuntimeException) {
            return $back->with('plaid_error', 'Plaid Sandbox 거래를 가져오지 못했습니다. 표시 중인 자료는 갱신되지 않았습니다. 연결 설정과 임시 계정 정리 상태를 확인하세요.');
        }

        // Replace the entire disposable snapshot. Receipts and their approval history stay untouched.
        $request->session()->put($key, ['rows' => $rows, 'fetched' => now('UTC')->format('Y-m-d H:i').' UTC']);

        return $back;
    }

    private function key(Request $request, Site $site, ?Project $project): string
    {
        return implode(':', ['plaid-sandbox', $request->user()->id, $site->company_id, $site->id, $project?->id ?? 'none']);
    }
}
