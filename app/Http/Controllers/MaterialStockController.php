<?php

namespace App\Http\Controllers;

use App\Models\MaterialReturnCredit;
use App\Models\MobileExpense;
use App\Models\User;
use App\Services\Finance\ExpenseReviewService;
use App\Services\Inventory\MaterialReturnFinanceService;
use App\Services\Inventory\MaterialStockService;
use App\Support\MaterialReceiptAccess;
use App\Support\PersonalAppAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class MaterialStockController extends Controller
{
    private function actor(Request $request): User
    {
        abort_unless(PersonalAppAccess::authenticated($request), 403, '개인 업무 계정으로 로그인하세요.');

        return $request->user();
    }

    public function page(Request $request)
    {
        abort_unless(MaterialReceiptAccess::canView($this->actor($request)), 403);

        return response()->view('attendance-app.material-stock')->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request, MaterialStockService $service)
    {
        $actor = $this->actor($request);
        $id = $request->integer('site_id') ?: MaterialReceiptAccess::sites($actor)->first()?->id;
        abort_unless($id, 403, '조회할 현장이 없습니다.');

        return response()->json($service->listing($actor, $id) + ['site_id' => $id])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, MaterialStockService $service)
    {
        $movement = $service->move($this->actor($request), $request->all());

        return response()->json(['success' => true, 'movement_id' => $movement->id]);
    }

    public function credit(Request $request, int $id, MaterialReturnFinanceService $service)
    {
        $request->validate(['evidence' => 'required|file']);
        $credit = $service->create($this->actor($request), $id, $request->all(), $request->file('evidence'));

        return response()->json(['success' => true, 'credit_id' => $credit->id, 'expense_id' => $credit->expense_id]);
    }

    public function cancel(Request $request, int $id, MaterialReturnFinanceService $service)
    {
        $request->validate(['reason' => 'required|string|min:8|max:2000']);
        $credit = $service->cancel($this->actor($request), $id, $request->string('reason')->toString());

        return response()->json(['success' => true, 'credit_id' => $credit->id]);
    }

    public function review(Request $request, int $id, MaterialReturnFinanceService $service)
    {
        $actor = $this->actor($request);
        $request->validate(['decision' => 'required|in:approved,rejected', 'reversal' => 'sometimes|boolean']);
        $credit = MaterialReturnCredit::findOrFail($id);
        $service->movement($actor, $credit->material_stock_movement_id);
        $expense = MobileExpense::findOrFail($request->boolean('reversal') ? $credit->reversal_expense_id : $credit->expense_id);
        $result = app(ExpenseReviewService::class)->review($expense, $request->string('decision')->toString(), $actor);

        return response()->json($result, $result['success'] ? 200 : 403);
    }

    public function evidence(Request $request, int $id, MaterialReturnFinanceService $service)
    {
        $credit = MaterialReturnCredit::findOrFail($id);
        $service->movement($this->actor($request), $credit->material_stock_movement_id);
        $disk = Storage::disk($credit->evidence_disk);
        abort_unless($disk->exists($credit->evidence_path), 404);
        abort_unless(hash_equals($credit->evidence_hash, hash('sha256', $disk->get($credit->evidence_path))), 409, '증빙 원본이 변경되었습니다. 관리자에게 확인하세요.');

        return $disk->download($credit->evidence_path, $credit->evidence_name, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
