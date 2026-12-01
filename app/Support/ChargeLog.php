<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// CL-076: one line per charge slip, for the ERP's charge log and the back-office Charge Log page.
// status: unpaid | converted (paid, became sales invoice receipt_number) | voided (charge cancelled) | converted_voided (its SI was voided later)
class ChargeLog
{
    public static function status(object $t): string
    {
        $paid = (int) $t->is_account_receivable_redeem === 1;
        if ((int) $t->is_void === 1) return $paid ? 'converted_voided' : 'voided';
        return $paid ? 'converted' : 'unpaid';
    }

    // $rows: transactional_db.transactions rows (is_account_receivable = 1)
    public static function lines($rows): array
    {
        if (count($rows) === 0) return [];
        $db = DB::connection('transactional_db');
        $machines = DB::table('pos_machines')->whereIn('id', collect($rows)->pluck('pos_machine_id')->unique())->get(['id', 'machine_number', 'name'])->keyBy('id');
        $branches = DB::table('branches')->whereIn('id', collect($rows)->pluck('branch_id')->unique())->get(['id', 'code', 'name'])->keyBy('id');
        $out = [];
        foreach ($rows as $t) {
            $m = ['branch_id' => $t->branch_id, 'pos_machine_id' => $t->pos_machine_id, 'transaction_id' => $t->transaction_id];
            $status = self::status($t);
            $paid = in_array($status, ['converted', 'converted_voided'], true);
            $pays = $paid ? $db->table('payments')->where($m)->where('is_void', (int) ($status === 'converted_voided'))
                ->where('is_account_receivable', 0)->groupBy('payment_type_name')
                ->select('payment_type_name', DB::raw('SUM(amount) s'))->pluck('s', 'payment_type_name') : collect();
            $mc = $machines[$t->pos_machine_id] ?? null; $b = $branches[$t->branch_id] ?? null;
            $req = (int) $t->is_void === 1 ? $db->table('audit_trails')->where($m)->where('action', 'like', 'TRANSACTION%VOID%')
                ->orderByDesc('treg')->first(['user_id', 'user_name']) : null;
            $out[] = [
                'key' => "{$t->branch_id}-{$t->pos_machine_id}-T{$t->transaction_id}",
                'branch' => ['id' => (int) $t->branch_id, 'code' => $b->code ?? null, 'name' => $b->name ?? null],
                'machine' => ['id' => (int) $t->pos_machine_id, 'machine_number' => $mc->machine_number ?? null, 'name' => $mc->name ?? null],
                'charge_number' => $t->charge_number ? (int) $t->charge_number : null, // branch series; null = made before the series
                'charge_no_text' => $t->charge_number ? str_pad((string) $t->charge_number, 4, '0', STR_PAD_LEFT) : null,
                'control_number' => $t->control_number,
                'charged_at' => $t->treg,
                'charge_account' => ['id' => $t->charge_account_id ? (int) $t->charge_account_id : null, 'name' => $t->charge_account_name],
                'amount' => round((float) $t->gross_sales, 2),
                'net_amount' => round((float) $t->net_sales, 2),
                'cashier_name' => $t->cashier_name,
                'status' => $status,
                'sales_invoice' => $paid ? [
                    'receipt_number' => $t->receipt_number,
                    'converted_at' => $t->account_receivable_redeem_at,
                    'payments' => collect($pays)->map(fn ($v, $k) => ['name' => $k, 'amount' => round((float) $v, 2)])->values(),
                ] : null,
                'void' => (int) $t->is_void === 1 ? [
                    'voided_at' => $t->void_at,
                    'requested_by' => $req->user_name ?? null,   // CL-077: the cashier logged in who did the void (from the machine's audit trail)
                    'requested_by_id' => isset($req->user_id) ? (int) $req->user_id : null,
                    'approved_by' => $t->void_by,       // the supervisor/admin who approved the void
                    'approved_by_id' => $t->void_by_id ? (int) $t->void_by_id : null,
                    'reason' => $t->void_remarks,
                ] : null,
                'last_changed_at' => (string) ($t->charge_log_change ?? $t->updated_at),
            ];
        }
        return $out;
    }

    // CL-077: last change = the charge row or its void entry in the audit trail (which can arrive a little later)
    public const CHANGE_SQL = "GREATEST(transactions.updated_at, COALESCE((SELECT MAX(a.created_at) FROM audit_trails a WHERE a.branch_id = transactions.branch_id AND a.pos_machine_id = transactions.pos_machine_id AND a.transaction_id = transactions.transaction_id AND a.action LIKE 'TRANSACTION%VOID%'), transactions.updated_at))";

    // numbers missing between the lowest and highest charge number of a branch (should be none)
    public static function missingNumbers(int $branchId): array
    {
        $nums = DB::connection('transactional_db')->table('transactions')->where('branch_id', $branchId)
            ->where('is_account_receivable', 1)->whereNotNull('charge_number')->pluck('charge_number')->map(fn ($n) => (int) $n)->unique()->sort()->values();
        if ($nums->isEmpty()) return [];
        return array_values(array_diff(range($nums->first(), $nums->last()), $nums->all()));
    }
}
