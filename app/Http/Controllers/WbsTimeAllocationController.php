<?php

namespace App\Http\Controllers;

use App\Models\PayrollTimesheet;
use App\Models\Site;
use App\Models\WbsItem;
use App\Services\Wbs\WbsTimeAllocationService;
use App\Support\AiInformationAccess;
use App\Support\PersonalAppAccess;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WbsTimeAllocationController extends Controller
{
    public function __construct(private readonly WbsTimeAllocationService $service) {}

    private function actor(Request $request)
    {
        abort_unless(PersonalAppAccess::authenticated($request), 403);
        $this->service->authorize($request->user());

        return $request->user();
    }

    public function page(Request $request)
    {
        $this->actor($request);

        return response()->view('attendance-app.labor-allocations')->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request)
    {
        $actor = $this->actor($request);
        $data = $request->validate(['site_id' => 'nullable|integer', 'date' => 'nullable|date_format:Y-m-d']);
        $sites = Site::where('status', 'active')->get()->filter(fn ($s) => AiInformationAccess::canUseSite($actor, $s));
        $site = isset($data['site_id']) ? $sites->firstWhere('id', $data['site_id']) : $sites->first();
        abort_if(isset($data['site_id']) && ! $site, 403);
        $date = $data['date'] ?? now()->toDateString();
        $rows = $site ? PayrollTimesheet::with('employee')->where('site_id', $site->id)->whereDate('work_date', $date)->get()
            ->map(function ($sheet) use ($actor) {
                try {
                    return $this->service->present($actor, $sheet);
                } catch (HttpException $e) {
                    if ($e->getStatusCode() !== 403) {
                        throw $e;
                    }

                    return null;
                }
            })->filter()->values()->all() : [];

        return response()->json(['sites' => $sites->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values(),
            'site_id' => $site?->id, 'date' => $date, 'rows' => $rows,
            'can_view_money' => $this->service->canMoney($actor), 'can_approve' => $this->service->canMoney($actor, 'approve'),
            'can_edit_money' => $this->service->canMoney($actor, 'edit'),
            'wbs' => $site ? WbsItem::where('site_id', $site->id)->where('level', WbsItem::LEVEL_SUBTASK)->get(['id', 'name', 'wbs_code']) : [],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function draft(Request $request, int $timesheet)
    {
        $actor = $this->actor($request);
        $row = $this->service->saveDraft($actor, $timesheet, $request->all());

        return response()->json(['row' => $this->service->present($actor, $row->timesheet)], 201);
    }

    public function approve(Request $request, int $allocation)
    {
        $actor = $this->actor($request);
        $row = $this->service->approve($actor, $allocation);

        return response()->json(['row' => $this->service->present($actor, $row->timesheet)]);
    }
}
