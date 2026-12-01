<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// CL-078: one line per sales invoice (SI), for the ERP's SI log and the back-office Sales Invoice Log page.
// status: valid | voided (post-void: when, requested by, approved by, reason). A returned item keeps the SI valid and shows the returned amount.
class SalesInvoiceLog
{
    public const VOID_ACTIONS = "a.action LIKE 'TRANSACTION%VOID%'";

    public const CHANGE_SQL = "GREATEST(transactions.updated_at, COALESCE((SELECT MAX(a.created_at) FROM audit_trails a WHERE a.branch_id = transactions.branch_id AND a.pos_machine_id = transactions.pos_machine_id AND a.transaction_id = transactions.transaction_id AND (a.action LIKE 'TRANSACTION%VOID%' OR a.action = 'ITEM RETURN')), transactions.updated_at))";

    public static function siNumber(?string $receipt): ?int
    {
        if ($receipt === null || $receipt === '') return null;
        $tail = preg_replace('/\D/', '', substr($receipt, strrpos($receipt, '-') === false ? 0 : strrpos($receipt, '-') + 1));
        return $tail === '' ? null : (int) $tail;
    }

    public static function lines($rows, bool $withItems = false): array
    {
        if (count($rows) === 0) return [];
        $db = DB::connection('transactional_db');
        $machines = DB::table('pos_machines')->whereIn('id', collect($rows)->pluck('pos_machine_id')->unique())->get(['id', 'machine_number', 'name'])->keyBy('id');
        $branches = DB::table('branches')->whereIn('id', collect($rows)->pluck('branch_id')->unique())->get(['id', 'code', 'name'])->keyBy('id');
        $out = [];
        foreach ($rows as $t) {
            $m = ['branch_id' => $t->branch_id, 'pos_machine_id' => $t->pos_machine_id, 'transaction_id' => $t->transaction_id];
            $voided = (int) $t->is_void === 1;
            $pays = $db->table('payments')->where($m)->where('is_void', (int) $voided)->where('is_account_receivable', 0)
                ->groupBy('payment_type_name')->select('payment_type_name', DB::raw('SUM(amount) s'))->pluck('s', 'payment_type_name');
            $req = $voided ? $db->table('audit_trails')->where($m)->where('action', 'like', 'TRANSACTION%VOID%')->orderByDesc('treg')->first(['user_id', 'user_name']) : null;
            $mc = $machines[$t->pos_machine_id] ?? null; $b = $branches[$t->branch_id] ?? null;
            $out[] = [
                'key' => "{$t->branch_id}-{$t->pos_machine_id}-T{$t->transaction_id}",
                'branch' => ['id' => (int) $t->branch_id, 'code' => $b->code ?? null, 'name' => $b->name ?? null],
                'machine' => ['id' => (int) $t->pos_machine_id, 'machine_number' => $mc->machine_number ?? null, 'name' => $mc->name ?? null],
                'si_number' => $t->receipt_number,
                'server_id' => (int) $t->id, // CL-078c: opens the receipt (with items) in the back office
                'invoiced_at' => $t->completed_at,
                'cashier_name' => $t->cashier_name,
                'customer_name' => $t->customer_name ?: null,
                'from_charge' => (int) $t->is_account_receivable === 1 ? [
                    'charge_number' => $t->charge_number ? (int) $t->charge_number : null,
                    'charge_no_text' => $t->charge_number ? str_pad((string) $t->charge_number, 4, '0', STR_PAD_LEFT) : null,
                    'charged_at' => $t->treg,
                    'charge_account' => ['id' => $t->charge_account_id ? (int) $t->charge_account_id : null, 'name' => $t->charge_account_name],
                ] : null,
                'gross_sales' => round((float) $t->gross_sales, 2),
                'discount' => round((float) $t->discount_amount, 2),
                'net_sales' => round((float) $t->net_sales, 2),
                'vatable_sales' => round((float) $t->vatable_sales, 2),
                'vat_amount' => round((float) $t->vat_amount, 2),
                'vat_exempt_sales' => round((float) $t->vat_exempt_sales, 2),
                'zero_rated_sales' => round((float) $t->total_zero_rated_amount, 2),
                'returned_amount' => round(abs((float) $t->total_return_amount), 2), // stored negative on the machine
                'tendered' => round((float) $t->tender_amount, 2),
                'change' => round((float) $t->change, 2),
                'cash_kept' => (!$voided && isset($pays['Cash'])) ? round((float) $pays['Cash'] - (float) $t->change, 2) : 0.0, // CL-083: cash handed over less change
                'x_key' => (int) $t->cut_off_id > 0 ? "{$t->branch_id}-{$t->pos_machine_id}-X{$t->cut_off_id}" : null, // CL-083: same key as /x-readings; null until the X is made
                'payments' /* as tendered: cash includes the change given back */ => collect($pays)->map(fn ($v, $k) => ['name' => $k, 'amount' => round((float) $v, 2)])->values(),
                'status' => $voided ? 'voided' : 'valid',
                'void' => $voided ? [
                    'voided_at' => $t->void_at,
                    'requested_by' => $req->user_name ?? null,
                    'requested_by_id' => isset($req->user_id) ? (int) $req->user_id : null,
                    'approved_by' => $t->void_by,
                    'approved_by_id' => $t->void_by_id ? (int) $t->void_by_id : null,
                    'reason' => $t->void_remarks,
                ] : null,
                'last_changed_at' => (string) ($t->si_log_change ?? $t->updated_at),
            ];
            if ($withItems) $out[count($out) - 1]['items'] = self::items($m);
        }
        return $out;
    }

    // item lines of one sale (only when asked: with_items)
    public static function items(array $m): array
    {
        $uom = DB::table('products')->leftJoin('unit_of_measurements', 'unit_of_measurements.id', '=', 'products.uom_id')
            ->whereIn('products.id', DB::connection('transactional_db')->table('orders')->where($m)->pluck('product_id'))
            ->pluck('unit_of_measurements.name', 'products.id');
        return DB::connection('transactional_db')->table('orders')->where($m)->orderBy('order_id')->get()
            ->each(fn ($o) => $o->uom_name = $uom[$o->product_id] ?? null)->map(fn ($o) => [
            'line' => (int) $o->order_id,
            'product_id' => (int) $o->product_id,
            'code' => $o->code,
            'part_number' => $o->part_number,
            'name' => $o->name,
            'unit' => $o->unit_name ?: ($o->uom_name ?? null), // CL-084: the machine leaves unit_name empty; fall back to the item's unit of sale
            'qty' => round((float) $o->qty, 4),
            'price' => round((float) $o->amount, 2),
            'original_price' => round((float) $o->original_amount, 2),   // differs when the price was changed at the counter
            'gross' => round((float) $o->gross, 2),
            'discount' => round((float) $o->discount_amount, 2),
            'total' => round((float) $o->total, 2),
            'vat_amount' => round((float) $o->vat_amount, 2),
            'unit_cost' => round((float) $o->cost, 4),        // CL-133 (Q3): cost per unit at the time of sale (the branch cost the machine had)
            'total_cost' => round((float) $o->total_cost, 2),
            'is_vatable' => (bool) $o->is_vatable,
            'is_zero_rated' => (bool) $o->is_zero_rated,
            'part_of_bundle' => (int) $o->bundle_order_id !== 0,          // a bundle's component line (not priced separately)
            'voided' => (bool) $o->is_void, 'voided_by' => $o->void_by, 'voided_at' => $o->void_at,
            'returned' => (bool) $o->is_return,
            'remarks' => $o->remarks,
        ])->values()->all();
    }

    // SI numbers missing in each machine's series (BIR: the series must run without gaps). [machine_id => [numbers]]
    // Done in the database (window function) so it stays quick on years of invoices.
    public static function missingNumbers(int $branchId): array
    {
        $gaps = DB::connection('transactional_db')->select("
            SELECT pos_machine_id, prev, n FROM (
                SELECT pos_machine_id, n, LAG(n) OVER (PARTITION BY pos_machine_id ORDER BY n) prev FROM (
                    SELECT DISTINCT pos_machine_id, CAST(SUBSTRING_INDEX(receipt_number, '-', -1) AS UNSIGNED) n
                    FROM transactions WHERE branch_id = ? AND receipt_number IS NOT NULL AND receipt_number != ''
                ) s
            ) x WHERE n - prev > 1 ORDER BY pos_machine_id, n", [$branchId]);
        $out = [];
        foreach ($gaps as $g) {
            for ($k = $g->prev + 1; $k < $g->n; $k++) {
                if (count($out[$g->pos_machine_id] ?? []) >= 200) { $out[$g->pos_machine_id][] = '...'; break 2; }
                $out[$g->pos_machine_id][] = $k;
            }
        }
        return $out;
    }
}
