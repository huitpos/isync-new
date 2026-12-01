<?php

namespace App\Http\Controllers\Api\Erp;

use App\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// CL-050: X readings with the cash breakdown, so the ERP can check each cashier's short/over itself.
// GET /api/erp/v1/x-readings?after=<cursor>&branch_id=&date_from=&date_to=&limit=
// For every X: cashier, shift, time, cash sales, charge-account cash received in the X's time window, payouts,
// cash fund, every cash count (time, amount, short/over), the POS short/over and a recomputed one.
// Sent once the X and its counts have been quiet 10 minutes; sent again (same key) if they change later.
class ErpXReadingController extends ErpController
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
        $limit = min(max((int) $request->input('limit', 50), 1), 200);
        $db = DB::connection('transactional_db');

        // last change of the X or of its cash counts
        $ch = "GREATEST(cut_offs.updated_at, COALESCE((SELECT MAX(s.updated_at) FROM safekeepings s WHERE s.branch_id = cut_offs.branch_id AND s.pos_machine_id = cut_offs.pos_machine_id AND s.cut_off_id = cut_offs.cut_off_id), cut_offs.updated_at))";
        $settled = now()->subMinutes((int) config('erp.z_settle_minutes', 10))->format('Y-m-d H:i:s');

        $q = $db->table('cut_offs')->where(function ($w) use ($branchIds, $feed) {
            foreach ($branchIds as $id) {
                $w->orWhere(fn ($b) => $b->where('branch_id', $id)->where('treg', '>=', $feed[$id] . ' 00:00:00'));
            }
        })->whereRaw("$ch <= ?", [$settled]);
        if ($request->filled('date_from')) $q->where('treg', '>=', $request->date_from . ' 00:00:00');
        if ($request->filled('date_to'))   $q->where('treg', '<=', $request->date_to . ' 23:59:59');
        if ($request->filled('after') && str_contains($request->after, '|')) {
            [$t, $id] = explode('|', $request->after, 2);
            $q->where(fn ($w) => $w->whereRaw("$ch > ?", [$t])->orWhere(fn ($x) => $x->whereRaw("$ch = ?", [$t])->where('id', '>', (int) $id)));
        }
        $rows = $q->select('cut_offs.*', DB::raw("$ch as erp_last_change"))->orderByRaw($ch)->orderBy('id')->limit($limit)->get();

        $branches = Branch::whereIn('id', $branchIds)->get(['id', 'name', 'code'])->keyBy('id');
        $machines = DB::table('pos_machines')->whereIn('branch_id', $branchIds)->get(['id', 'machine_number', 'name'])->keyBy('id');

        $data = [];
        foreach ($rows as $x) {
            $m = ['branch_id' => $x->branch_id, 'pos_machine_id' => $x->pos_machine_id];
            $c = \App\Support\XCash::breakdown($x); // CL-054: shared with the back-office X report
            $from = $c['window_from']; $counts = $c['counts']; $payouts = $c['payout_list'];
            $pays = $db->table('payments')->where($m)->where('cut_off_id', $x->cut_off_id)->where('is_void', 0)
                ->groupBy('payment_type_name')->select('payment_type_name', DB::raw('SUM(amount) s'))->pluck('s', 'payment_type_name');
            // CL-084: payments as money kept (cash net of change), same helper as the Z feed; the handed-over amounts stay in payments_tendered
            $kept = \App\Support\PaymentSplit::byType($x->branch_id, $x->pos_machine_id, [$x->cut_off_id]);
            $typeNames = DB::table('payment_types')->whereIn('id', array_keys($kept))->pluck('name', 'id');

            $b = $branches[$x->branch_id] ?? null;
            $mc = $machines[$x->pos_machine_id] ?? null;

            $data[] = [
                'key' => "{$x->branch_id}-{$x->pos_machine_id}-X{$x->cut_off_id}",
                'z_key' => $x->end_of_day_id ? "{$x->branch_id}-{$x->pos_machine_id}-{$x->end_of_day_id}" : null, // null until its Z is made
                'branch' => ['id' => (int) $x->branch_id, 'code' => $b->code ?? null, 'name' => $b->name ?? null],
                'machine' => ['id' => (int) $x->pos_machine_id, 'machine_number' => $mc->machine_number ?? null, 'name' => $mc->name ?? null],
                'x_number' => (int) $x->reading_number,
                'cashier_name' => $x->cashier_name,
                'shift' => $x->shift_number,
                'time' => $x->treg,
                'window_from' => $from, // previous X of this machine (null = first X)
                'gross_sales' => round((float) $x->gross_sales, 2),
                'net_sales_with_vat' => round((float) $x->net_sales, 2),
                'payments' => collect($kept)->map(fn ($v, $id) => ['payment_type_id' => (int) $id, 'name' => $typeNames[$id] ?? null, 'amount' => round((float) $v, 2)])->values(), // CL-084: kept (cash net of change)
                'payments_tendered' => collect($pays)->map(fn ($v, $k) => ['name' => $k, 'amount' => round((float) $v, 2)])->values(), // as handed over, before change
                'cash' => [
                    'cash_sales' => $c['cash_sales'],
                    'charge_cash_received' => $c['charge_cash_received'],
                    'payouts' => $c['payouts'],
                    'expected' => $c['expected'],               // cash the drawer should hold from this X's activity (change fund excluded)
                    'counted' => $c['counted'],                 // total of the cash counts in this X
                    'short_over_pos' => $c['short_over_pos'],   // as printed on the X
                    'short_over_recomputed' => $c['short_over_recomputed'], // counted - expected, from the parts above
                    'cash_fund' => $c['cash_fund'],             // recorded separately, not in expected
                ],
                'counts' => $counts->map(fn ($c) => ['time' => $c->treg, 'amount' => round((float) $c->amount, 2),
                    'short_over' => round((float) $c->short_over, 2), 'cashier_name' => $c->cashier_name,
                    'approved_by' => $c->authorize_name, 'at_x_reading' => (bool) $c->is_auto])->values(),
                'payout_list' => $payouts->map(fn ($p) => ['time' => $p->treg, 'amount' => round((float) $p->amount, 2),
                    'reason' => $p->reason, 'cashier_name' => $p->cashier_name, 'approved_by' => $p->authorize_name])->values(),
                'last_changed_at' => $x->erp_last_change,
            ];
        }
        $last = $rows->last();
        return $this->ok($data, count($data), [
            'next_after' => $last ? ($last->erp_last_change . '|' . $last->id) : $request->input('after'),
            'has_more' => count($data) === $limit,
        ]);
    }
}
