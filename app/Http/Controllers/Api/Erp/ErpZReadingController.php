<?php

namespace App\Http\Controllers\Api\Erp;

use App\Models\Branch;
use App\Models\DiscountType;
use App\Models\PaymentType;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// CL-037: ERP API step 2 - Z readings + items sold.
// GET /api/erp/v1/z-readings?after=<cursor>&branch_id=&date_from=&date_to=&limit=
// Same figures as the back office "Z Reading Report" export (same columns, same calculation), plus
// department totals, items sold and a unique key. Payments/discounts are matched by MACHINE + Z
// (the export matches by Z number within the branch only, which mixes machines when a branch has 2+ cashiers).
class ErpZReadingController extends ErpController
{
    public function index(Request $request)
    {
        $companyId = $this->companyId($request);
        $branchIds = Branch::where('company_id', $companyId)->pluck('id');
        if ($request->filled('branch_id')) {
            $branchIds = $branchIds->intersect([(int) $request->branch_id])->values();
        }
        $limit = min(max((int) $request->input('limit', 50), 1), 200);

        // CL-047 (was CL-039 per company): only branches with a feed start date, and only Zs from that date on
        $feed = $this->branchFeedFrom($request);
        $branchIds = $branchIds->filter(fn ($id) => isset($feed[$id]))->values();
        if ($branchIds->isEmpty()) {
            return $this->ok([], 0, ['next_after' => $request->input('after'), 'has_more' => false, 'waiting' => [],
                'message' => 'ERP feed not opened yet for these branches (feed start date not set).']);
        }
        $q = DB::connection('transactional_db')->table('end_of_days')->where(function ($w) use ($branchIds, $feed) {
            foreach ($branchIds as $id) {
                $w->orWhere(function ($b) use ($id, $feed) {
                    $b->where('branch_id', $id)->whereRaw('COALESCE(generated_date, treg) >= ?', [$feed[$id] . ' 00:00:00']);
                });
            }
        });
        // date filters use the business date (generated_date), not the saved date
        if ($request->filled('date_from')) $q->where('generated_date', '>=', $request->date_from . ' 00:00:00');
        if ($request->filled('date_to'))   $q->where('generated_date', '<=', $request->date_to . ' 23:59:59');
        // CL-042: a Z is sent only when (a) all its X readings are on the server and (b) neither it nor any of its
        // parts changed in the last few minutes. Order and cursor follow the last change, so a Z whose parts
        // arrive or change later is sent AGAIN with the same key (replace it in the ERP).
        $ch = 'COALESCE(erp_changed_at, updated_at)';
        $xComplete = '(beg_reading_number IS NULL OR beg_reading_number = 0 OR (SELECT COUNT(*) FROM cut_offs c WHERE c.branch_id = end_of_days.branch_id AND c.pos_machine_id = end_of_days.pos_machine_id AND c.end_of_day_id = end_of_days.end_of_day_id) >= end_reading_number - beg_reading_number + 1)';
        $settledBefore = now()->subMinutes((int) config('erp.z_settle_minutes', 10))->format('Y-m-d H:i:s');

        $waiting = (clone $q)->where(function ($w) use ($ch, $xComplete, $settledBefore) {
            $w->whereRaw("NOT $xComplete")->orWhereRaw("$ch > ?", [$settledBefore]);
        })->orderBy('generated_date')->limit(100)->get()->map(function ($z) use ($ch, $settledBefore) {
            $xs = DB::connection('transactional_db')->table('cut_offs')->where('branch_id', $z->branch_id)->where('pos_machine_id', $z->pos_machine_id)->where('end_of_day_id', $z->end_of_day_id)->count();
            $expected = ($z->beg_reading_number ?? 0) > 0 ? $z->end_reading_number - $z->beg_reading_number + 1 : null;
            return [
                'key' => "{$z->branch_id}-{$z->pos_machine_id}-{$z->end_of_day_id}",
                'z_number' => (int) $z->reading_number,
                'business_date' => $z->generated_date ? substr($z->generated_date, 0, 10) : null,
                'reason' => ($expected !== null && $xs < $expected)
                    ? "waiting for X readings ($xs of $expected on the server)"
                    : 'parts still arriving (sent once quiet for ' . (int) config('erp.z_settle_minutes', 10) . ' minutes)',
            ];
        })->values();

        $q->whereRaw($xComplete)->whereRaw("$ch <= ?", [$settledBefore]);
        // cursor = "<last change>|<id>" of the last Z received; returns Zs new or changed after it
        if ($request->filled('after') && str_contains($request->after, '|')) {
            [$t, $id] = explode('|', $request->after, 2);
            $q->where(function ($w) use ($ch, $t, $id) {
                $w->whereRaw("$ch > ?", [$t])->orWhere(function ($x) use ($ch, $t, $id) {
                    $x->whereRaw("$ch = ?", [$t])->where('id', '>', (int) $id);
                });
            });
        }
        $rows = $q->select('end_of_days.*', DB::raw("$ch as erp_last_change"))->orderByRaw($ch)->orderBy('id')->limit($limit)->get();

        $branches = Branch::whereIn('id', $branchIds)->get(['id', 'name', 'code'])->keyBy('id');
        $machines = DB::table('pos_machines')->whereIn('branch_id', $branchIds)->get(['id', 'machine_number', 'name'])->keyBy('id');
        $paymentTypes = PaymentType::where('company_id', $companyId)->orWhere('company_id', null)->orderBy('id')->get(['id', 'name']);
        $discountTypes = DiscountType::where('company_id', $companyId)->orWhere('company_id', null)->orderBy('id')->get(['id', 'name']);

        $data = [];
        foreach ($rows as $z) {
            $cutOffIds = DB::connection('transactional_db')->table('cut_offs')
                ->where('branch_id', $z->branch_id)->where('pos_machine_id', $z->pos_machine_id)
                ->where('end_of_day_id', $z->end_of_day_id)->pluck('cut_off_id')->unique()->values();

            // CL-040: each machine line is counted once even if it was saved twice (no DB guard on these tables)
            $tdb = DB::connection('transactional_db');
            $paySums = \App\Support\PaymentSplit::byType($z->branch_id, $z->pos_machine_id, $cutOffIds); // CL-055: cash net of change
            $discOnce = $tdb->table('discounts')
                ->where('branch_id', $z->branch_id)->where('pos_machine_id', $z->pos_machine_id)
                ->where('is_void', false)->whereIn('cut_off_id', $cutOffIds)
                ->groupBy('discount_id', 'discount_type_id')->select('discount_type_id', DB::raw('MAX(discount_amount) discount_amount'));
            $discSums = $tdb->query()->fromSub($discOnce, 'd')
                ->groupBy('discount_type_id')->select('discount_type_id', DB::raw('SUM(discount_amount) s'))->pluck('s', 'discount_type_id');

            $departments = DB::connection('transactional_db')->table('end_of_day_departments')
                ->where('branch_id', $z->branch_id)->where('pos_machine_id', $z->pos_machine_id)
                ->where('end_of_day_id', $z->end_of_day_id)->get()
                ->unique('end_of_day_department_id') // CL-040: count each machine line once
                ->map(fn ($d) => ['department_id' => $d->department_id ?? null, 'name' => $d->name ?? null,
                    'amount' => round((float) ($d->amount ?? 0), 2), 'transaction_count' => (int) ($d->transaction_count ?? 0)])->values();

            $itemOnce = $tdb->table('end_of_day_products')
                ->where('branch_id', $z->branch_id)->where('pos_machine_id', $z->pos_machine_id)
                ->where('end_of_day_id', $z->end_of_day_id)
                ->groupBy('end_of_day_product_id', 'product_id')->select('product_id', DB::raw('MAX(qty) qty'));
            $itemRows = $tdb->query()->fromSub($itemOnce, 'i')
                ->groupBy('product_id')->select('product_id', DB::raw('SUM(qty) q'))->get();
            $products = Product::whereIn('id', $itemRows->pluck('product_id'))->get(['id', 'code', 'name'])->keyBy('id');
            $items = $itemRows->map(fn ($i) => ['product_id' => (int) $i->product_id,
                'code' => $products[$i->product_id]->code ?? null, 'name' => $products[$i->product_id]->name ?? null,
                'qty' => round((float) $i->q, 4)])->values();

            $m = $machines[$z->pos_machine_id] ?? null;
            $b = $branches[$z->branch_id] ?? null;
            $data[] = [
                'key' => "{$z->branch_id}-{$z->pos_machine_id}-{$z->end_of_day_id}", // unique per Z: never count twice
                'branch' => ['id' => (int) $z->branch_id, 'code' => $b->code ?? null, 'name' => $b->name ?? null],
                'machine' => ['id' => (int) $z->pos_machine_id, 'machine_number' => $m->machine_number ?? null, 'name' => $m->name ?? null],
                'z_number' => (int) $z->reading_number,
                // business_date = the day the Z belongs to (when it was made). Use this in the ERP.
                // date = as in the Z Reading Report export, which is when the Z was SAVED on the server
                // (a Z made offline and uploaded the next morning shows the next day there).
                'business_date' => $z->generated_date ? substr($z->generated_date, 0, 10) : substr((string) $z->treg, 0, 10),
                'date' => $z->treg,
                'generated_date' => $z->generated_date,
                'received_at' => $z->created_at,
                'last_changed_at' => $z->erp_last_change, // CL-042: a Z received again with a later time replaces the earlier copy
                // same columns as the Z Reading Report export
                'beginning_or' => $z->beginning_or,
                'ending_or' => $z->ending_or,
                'beginning_balance' => round((float) $z->beginning_amount, 2),
                'ending_balance' => round((float) $z->ending_amount, 2),
                'gross_sales' => round((float) $z->gross_sales, 2),
                'net_sales' => round((float) $z->net_sales - (float) $z->vat_amount, 2), // as in the report (net of VAT)
                'vatable_sales' => round((float) $z->vatable_sales, 2),
                'vat_exempt_sales' => round((float) $z->vat_exempt_sales, 2),
                'vat_discount' => round((float) $z->vat_expense, 2),
                'vat_amount' => round((float) $z->vat_amount, 2),
                'service_charge' => round((float) $z->total_service_charge, 2),
                'payments' => $paymentTypes->map(fn ($p) => ['payment_type_id' => $p->id, 'name' => $p->name, 'amount' => round((float) ($paySums[$p->id] ?? 0), 2)])->values(),
                'void' => round((float) $z->void_amount, 2),
                'discounts' => $discountTypes->map(fn ($d) => ['discount_type_id' => $d->id, 'name' => $d->name, 'amount' => round((float) ($discSums[$d->id] ?? 0), 2)])->values(),
                'cashier_name' => $z->cashier_name,
                'x_reading_beginning' => $z->beg_reading_number,
                'x_reading_ending' => $z->end_reading_number,
                // extra figures not in the report
                'net_sales_with_vat' => round((float) $z->net_sales, 2),
                'total_transactions' => (int) $z->total_transactions,
                'void_qty' => (int) ($z->void_qty ?? 0),
                'total_discount' => round((float) $z->total_discount_amount, 2),
                'zero_rated' => round((float) ($z->total_zero_rated_amount ?? 0), 2),
                'total_payout' => round((float) $z->total_payout, 2),
                'total_short_over' => round((float) ($z->total_short_over ?? 0), 2),
                'total_cash_fund' => round((float) ($z->total_cash_fund ?? 0), 2),
                'total_return' => round((float) ($z->total_return ?? 0), 2),
                'departments' => $departments,
                'items' => $items,
            ];
        }

        $last = $rows->last();
        return $this->ok($data, count($data), [
            'next_after' => $last ? ($last->erp_last_change . '|' . $last->id) : $request->input('after'),
            'has_more' => count($data) === $limit,
            'waiting' => $waiting, // CL-042: Zs not sent yet, and why
        ]);
    }
}
