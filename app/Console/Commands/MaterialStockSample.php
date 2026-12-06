<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\MaterialReceipt;
use App\Models\MobileExpense;
use App\Models\Project;
use App\Models\PurchaseRequestAttachment;
use App\Models\Site;
use App\Models\User;
use App\Models\WbsItem;
use App\Services\Finance\ExpenseReviewService;
use App\Services\Inventory\MaterialReceiptService;
use App\Services\Inventory\MaterialReturnFinanceService;
use App\Services\Inventory\MaterialStockService;
use App\Services\Procurement\PurchaseRequestService;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Synthetic, rollback-only acceptance proof. Never enables a production writer. */
class MaterialStockSample extends Command
{
    protected $signature = 'material-stock:sample {--allow-synthetic : Explicitly allow temporary synthetic fixtures}';

    protected $description = 'Run purchase/receipt/use/transfer/return/credit acceptance with unconditional rollback (non-production only)';

    public function handle(MaterialStockService $stock, MaterialReturnFinanceService $finance, PurchaseRequestService $purchases, MaterialReceiptService $receiving, ExpenseReviewService $reviews): int
    {
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $sampleHost = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || str_ends_with($host, '.test')
            || (app()->environment('staging') && str_contains($host, 'staging') && str_ends_with($host, '.laravel.cloud'));
        if (! $this->option('allow-synthetic') || ! app()->environment(['local', 'testing', 'staging']) || ! $sampleHost) {
            $this->error('Only local/testing/staging with --allow-synthetic and a non-production APP_URL may run this rollback sample.');

            return self::FAILURE;
        }
        $prefix = 'SYN-STOCK-'.strtoupper(Str::random(8));
        $level = DB::transactionLevel();
        $previousActor = auth()->user();
        $previousBus = Bus::getFacadeRoot();
        $previousDisk = config('filesystems.wbs_photos_disk');
        $previousDocumentDisk = config('document-intelligence.disk');
        $paths = [];
        $requestId = null;
        $steps = [];
        $result = self::SUCCESS;
        DB::beginTransaction();
        Bus::fake();
        config(['filesystems.wbs_photos_disk' => 'local', 'document-intelligence.disk' => 'local']);
        try {
            $company = Company::create(['code' => $prefix, 'name' => $prefix.' synthetic only', 'status' => 'active']);
            $site = Site::create(['company_id' => $company->id, 'code' => $prefix.'-A', 'name' => $prefix.' A', 'status' => 'active']);
            $target = Site::create(['company_id' => $company->id, 'code' => $prefix.'-B', 'name' => $prefix.' B', 'status' => 'active']);
            $actor = User::forceCreate(['name' => $prefix, 'email' => strtolower($prefix).'@example.invalid', 'password' => bcrypt(Str::random(40)),
                'access_role' => 'admin', 'account_status' => 'active', 'access_scope' => 'company', 'allowed_company_id' => $company->id, 'purchase_request_enabled' => true, 'purchase_buy_enabled' => true]);
            auth()->setUser($actor);
            $project = Project::create(['company_id' => $company->id, 'site_id' => $site->id, 'project_code' => $prefix, 'name' => $prefix, 'construction_type' => 'mechanical']);
            $wbs = WbsItem::create(['site_id' => $site->id, 'project_code' => $prefix, 'wbs_code' => $prefix.'-PIPE', 'name' => 'Synthetic pipe', 'level' => 'subtask', 'progress' => 0]);
            $row = $purchases->create(['site_id' => $site->id, 'request_key' => (string) Str::uuid(), 'lines' => [['name' => 'Synthetic reducer', 'quantity' => 10, 'unit' => 'EA', 'wbs_item_id' => $wbs->id]]])['request'];
            $requestId = $row['id'];
            $row = $purchases->upload($row['id'], UploadedFile::fake()->createWithContent('sample-order.pdf', "%PDF-1.4\nSYNTHETIC ORDER"), 'order')['request'];
            foreach (PurchaseRequestAttachment::where('purchase_request_id', $requestId)->get() as $attachment) {
                $paths[] = [$attachment->disk, $attachment->path];
            }
            $row = $purchases->action($row['id'], ['action' => 'order', 'version' => $row['version'], 'request_key' => (string) Str::uuid(), 'vendor' => $prefix.' supplier', 'order_number' => $prefix, 'amount' => 50, 'currency' => 'USD'])['request'];
            $saved = $receiving->save(['site_id' => $site->id, 'received_on' => now()->toDateString(), 'vendor' => $prefix.' supplier', 'po_no' => $prefix, 'analysis' => ['currency' => 'USD'],
                'lines' => [['name' => 'Synthetic reducer', 'quantity' => 10, 'unit' => 'EA', 'unit_price' => 5]]]);
            throw_unless($saved['success'], new \RuntimeException($saved['error'] ?? 'Receipt failed'));
            $confirmed = $receiving->confirm($saved['id']);
            throw_unless($confirmed['success'], new \RuntimeException($confirmed['error'] ?? 'Confirm failed'));
            $receipt = MaterialReceipt::findOrFail($saved['id']);
            $line = $receipt->lines->first();
            $purchases->action($row['id'], ['action' => 'receive', 'version' => $row['version'], 'receipt_id' => $receipt->id,
                'allocations' => [['request_line_id' => $row['lines'][0]['id'], 'receipt_line_id' => $line->id, 'quantity' => 10]]]);
            $expense = MobileExpense::where('source_ref', 'material-receipt:'.$receipt->id)->firstOrFail();
            throw_unless($reviews->review($expense, 'approved', $actor)['success'], new \RuntimeException('Source expense review failed'));
            $base = ['site_id' => $site->id, 'line_id' => $line->id, 'occurred_on' => now()->toDateString(), 'note' => 'Synthetic acceptance evidence'];
            $use = $stock->move($actor, $base + ['kind' => 'use', 'quantity' => 6, 'wbs_item_id' => $wbs->id, 'request_key' => (string) Str::uuid()]);
            $transferPayload = $base + ['kind' => 'transfer', 'quantity' => 2, 'to_site_id' => $target->id, 'request_key' => (string) Str::uuid()];
            $transfer = $stock->move($actor, $transferPayload);
            $retry = $stock->move($actor, $transferPayload);
            throw_unless($retry->id === $transfer->id, new \RuntimeException('Duplicate transfer created'));
            $return = $stock->move($actor, $base + ['kind' => 'return', 'quantity' => 1, 'request_key' => (string) Str::uuid()]);
            $snapshot = $stock->listing($actor, $site->id)['rows'][0];
            $steps[] = ['stage' => 'physical', 'purchase_request_id' => $requestId, 'receipt_id' => $receipt->id, 'source_expense_id' => $expense->id,
                'use_id' => $use->id, 'transfer_id' => $transfer->id, 'return_id' => $return->id, 'remaining_source' => $snapshot['balance'],
                'remaining_target' => $stock->balances($line)[$target->id] / 1000, 'holdings' => $snapshot['holdings'], 'usage_by_wbs' => $snapshot['usage_by_wbs'], 'cost' => $snapshot['cost'], 'duplicate_transfer_same_id' => true];
            $credit = $finance->create($actor, $return->id, ['supplier_reference' => $prefix.'-CREDIT', 'currency' => 'USD', 'quantity' => 1, 'amount' => 5,
                'note' => 'Synthetic USD supplier original quantity and credit checked', 'request_key' => (string) Str::uuid()], UploadedFile::fake()->createWithContent('sample-credit.pdf', "%PDF-1.4\nSYNTHETIC CREDIT USD 5"));
            $paths[] = [$credit->evidence_disk, $credit->evidence_path];
            $reviews->review(MobileExpense::findOrFail($credit->expense_id), 'approved', $actor);
            $steps[] = ['stage' => 'credit_approved', 'credit_id' => $credit->id, 'credit_expense_id' => $credit->expense_id,
                'net_approved_cost' => (float) MobileExpense::where('company_id', $company->id)->where('status', 'approved')->sum('amount'), 'followup' => $finance->followupState($actor, $return->id)];
            $credit = $finance->cancel($actor, $credit->id, 'Synthetic supplier rescinded credit; physical stock returned');
            $reviews->review(MobileExpense::findOrFail($credit->reversal_expense_id), 'approved', $actor);
            $reverse = $stock->move($actor, $base + ['kind' => 'reversal', 'quantity' => 1, 'reversal_of_id' => $return->id, 'request_key' => (string) Str::uuid()]);
            $steps[] = ['stage' => 'correction', 'reverse_movement_id' => $reverse->id, 'offset_expense_id' => $credit->reversal_expense_id,
                'remaining_source' => $stock->balances($line)[$site->id] / 1000,
                'net_approved_cost' => (float) MobileExpense::where('company_id', $company->id)->where('status', 'approved')->sum('amount'), 'construction_progress' => $wbs->fresh()->progress,
                'followup' => $finance->followupState($actor, $return->id)];
            throw_unless($snapshot['balance'] == 1 && $steps[1]['net_approved_cost'] === 45.0 && $steps[2]['net_approved_cost'] === 50.0 && $wbs->fresh()->progress === 0, new \RuntimeException('Acceptance totals mismatch'));
        } catch (\Throwable $e) {
            $result = self::FAILURE;
            $steps[] = ['stage' => 'failed', 'error' => $e->getMessage()];
        } finally {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            foreach ($paths as [$disk, $path]) {
                try {
                    if (! Storage::disk($disk)->delete($path)) {
                        throw new \RuntimeException('Sample evidence cleanup failed');
                    }
                } catch (\Throwable $e) {
                    $steps[] = ['stage' => 'cleanup_failed', 'error' => $e->getMessage()];
                    $result = self::FAILURE;
                }
            }
            config(['filesystems.wbs_photos_disk' => $previousDisk, 'document-intelligence.disk' => $previousDocumentDisk]);
            Bus::swap($previousBus);
            $previousActor ? auth()->setUser($previousActor) : auth()->forgetUser();
        }
        $this->line(json_encode(['sample' => $prefix, 'rolled_back' => true, 'external_jobs_faked' => true, 'steps' => $steps], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return $result;
    }
}
