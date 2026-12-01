<?php

namespace App\Http\Controllers\Api\Erp;

use App\Models\Branch;
use App\Support\ChargeLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// CL-076: charge log for the ERP. GET /api/erp/v1/charges?after=<cursor>&branch_id=&date_from=&date_to=&limit=
// Every charge slip with its Charge No., customer, amount, and what became of it:
// unpaid, converted to a sales invoice (SI no., when, how paid), or voided (when, approved by, reason).
// A charge is sent again (same key) each time it changes, so the ERP just keeps the newest copy per key.
class ErpChargeController extends ErpController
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
        $limit = min(max((int) $request->input('limit', 100), 1), 500);
        $settled = now()->subMinutes(2)->format('Y-m-d H:i:s'); // let the machine finish sending first

        $q = DB::connection('transactional_db')->table('transactions')->where('is_account_receivable', 1)
            ->where(function ($w) use ($branchIds, $feed) {
                foreach ($branchIds as $id) {
                    $w->orWhere(fn ($b) => $b->where('branch_id', $id)->where('treg', '>=', $feed[$id] . ' 00:00:00'));
                }
            })->whereRaw(ChargeLog::CHANGE_SQL . ' <= ?', [$settled]);
        $ch = ChargeLog::CHANGE_SQL;
        if ($request->filled('date_from')) $q->where('treg', '>=', $request->date_from . ' 00:00:00');
        if ($request->filled('date_to'))   $q->where('treg', '<=', $request->date_to . ' 23:59:59');
        if ($request->filled('after') && str_contains($request->after, '|')) {
            [$t, $id] = explode('|', $request->after, 2);
            $q->where(fn ($w) => $w->whereRaw("$ch > ?", [$t])->orWhere(fn ($x) => $x->whereRaw("$ch = ?", [$t])->where('id', '>', (int) $id)));
        }
        $rows = $q->select('transactions.*', DB::raw("$ch as charge_log_change"))->orderByRaw($ch)->orderBy('id')->limit($limit)->get();
        $data = ChargeLog::lines($rows);
        $last = $rows->last();
        return $this->ok($data, count($data), [
            'next_after' => $last ? ($last->charge_log_change . '|' . $last->id) : $request->input('after'),
            'has_more' => count($data) === $limit,
            'missing_charge_numbers' => $branchIds->mapWithKeys(fn ($id) => [$id => ChargeLog::missingNumbers($id)])->filter()->all(),
        ]);
    }
}
