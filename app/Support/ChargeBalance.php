<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// CL-060: what a charge account still owes = its charges not yet paid (not voided / backed out).
// Each sale counted once even if uploaded more than once.
class ChargeBalance
{
    /** @return array<int,float> account id => unpaid amount */
    public static function unpaid(array $accountIds): array
    {
        if (!$accountIds) return [];
        $rows = DB::connection('transactional_db')->query()->fromSub(
            DB::connection('transactional_db')->table('transactions')
                ->where('is_account_receivable', 1)->where('is_account_receivable_redeem', 0)
                ->where('is_void', 0)->where('is_back_out', 0)->where('is_complete', 1)
                ->whereIn('charge_account_id', $accountIds)
                ->selectRaw('charge_account_id, branch_id, pos_machine_id, transaction_id, MAX(net_sales) AS amount')
                ->groupBy('charge_account_id', 'branch_id', 'pos_machine_id', 'transaction_id'), 'x')
            ->selectRaw('charge_account_id, SUM(amount) AS unpaid')->groupBy('charge_account_id')->pluck('unpaid', 'charge_account_id');
        $out = [];
        foreach ($accountIds as $id) $out[(int) $id] = round((float) ($rows[$id] ?? 0), 2);
        return $out;
    }

    public static function isAdmin($user): bool
    {
        return $user && ($user->hasRole('company_admin') || $user->hasRole('super_admin'));
    }
}
