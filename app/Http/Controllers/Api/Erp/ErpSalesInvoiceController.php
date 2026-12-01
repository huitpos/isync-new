<?php

namespace App\Http\Controllers\Api\Erp;

use App\Models\Branch;
use App\Support\SalesInvoiceLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// CL-078: sales invoice (SI) log for the ERP. GET /api/erp/v1/sales-invoices?after=<cursor>&branch_id=&date_from=&date_to=&limit=
// Every SI with its amounts, VAT split, payments, the charge it came from (if any), returns,
// and if voided: when, requested by, approved by, reason. Resent (same key) whenever it changes.
// missing_si_numbers: SI numbers missing in each machine's series, per branch.
// Items only on request: with_items=1 together with key=<one SI's key> or one day (date_from = date_to).
class ErpSalesInvoiceController extends ErpController
{
    public function index(Request $request)
    {
        $companyId = $this->companyId($request);
        $branchIds = Branch::where('company_id', $companyId)->pluck('id');
        if ($request->filled('branch_id')) {
            $branchIds = $branchIds->intersect([(int) $request->branch_id])->values();
        }
        $feed = $this->branchFeedFrom($request);
        $branchIds = $branchIds->filter(fn ($id) => isset($feed[$id]))->values();
        if ($branchIds->isEmpty()) {
            return $this->ok([], 0, ['next_after' => $request->input('after'), 'has_more' => false,
                'message' => 'ERP feed not opened yet for these branches (feed start date not set).']);
        }
        $withItems = $request->boolean('with_items');
        $oneDay = $request->filled('date_from') && $request->input('date_from') === $request->input('date_to');
        if ($withItems && !$request->filled('key') && !$oneDay) {
            return response()->json(['success' => false, 'message' => 'with_items needs key=<one SI> or one day (date_from = date_to).'], 422);
        }
        $limit = min(max((int) $request->input('limit', 100), 1), $withItems ? 1000 : 500);
        $settled = now()->subMinutes(2)->format('Y-m-d H:i:s'); // let the machine finish sending first

        $q = DB::connection('transactional_db')->table('transactions')->whereNotNull('receipt_number')->where('receipt_number', '!=', '')
            ->where(function ($w) use ($branchIds, $feed) {
                foreach ($branchIds as $id) {
                    $w->orWhere(fn ($b) => $b->where('branch_id', $id)->where('completed_at', '>=', $feed[$id] . ' 00:00:00'));
                }
            })->whereRaw(SalesInvoiceLog::CHANGE_SQL . ' <= ?', [$settled]);
        $ch = SalesInvoiceLog::CHANGE_SQL;
        if ($request->filled('date_from')) $q->where('completed_at', '>=', $request->date_from . ' 00:00:00');
        if ($request->filled('date_to'))   $q->where('completed_at', '<=', $request->date_to . ' 23:59:59');
        if ($request->filled('key')) {
            if (!preg_match('/^(\d+)-(\d+)-T(\d+)$/', (string) $request->key, $k)) {
                return response()->json(['success' => false, 'message' => 'key looks like 3-6-T6 (branch-machine-T<transaction>).'], 422);
            }
            $q->where('branch_id', (int) $k[1])->where('pos_machine_id', (int) $k[2])->where('transaction_id', (int) $k[3]);
        }
        if ($request->filled('after') && str_contains($request->after, '|')) {
            [$t, $id] = explode('|', $request->after, 2);
            $q->where(fn ($w) => $w->whereRaw("$ch > ?", [$t])->orWhere(fn ($x) => $x->whereRaw("$ch = ?", [$t])->where('id', '>', (int) $id)));
        }
        $rows = $q->select('transactions.*', DB::raw("$ch as si_log_change"))->orderByRaw($ch)->orderBy('id')->limit($limit)->get();
        $data = SalesInvoiceLog::lines($rows, $withItems);
        $last = $rows->last();
        return $this->ok($data, count($data), [
            'next_after' => $last ? ($last->si_log_change . '|' . $last->id) : $request->input('after'),
            'has_more' => count($data) === $limit,
            'missing_si_numbers' => $branchIds->mapWithKeys(fn ($id) => [$id => SalesInvoiceLog::missingNumbers($id)])->filter()->all(),
        ]);
    }
}
