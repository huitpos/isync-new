<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// CL-054: one place that works out an X reading's cash, used by the ERP API (/x-readings), the back-office
// X Reading Report screen and its Excel download, so all three always agree.
// expected = cash sales (after change) + charge-account cash received in the X's time window (less settlement
// change) - payouts; counted = the X's cash counts; recomputed short/over = counted - expected.
// Change fund is shown separately and is NOT in expected (cashiers count without it).
class XCash
{
    public static function breakdown(object $x): array
    {
        $db = DB::connection('transactional_db');
        $m = ['branch_id' => $x->branch_id, 'pos_machine_id' => $x->pos_machine_id];
        $from = $db->table('cut_offs')->where($m)->where('reading_number', '<', $x->reading_number)->max('treg');

        $cashSales = (float) $db->table('transactions')->where($m)->where('cut_off_id', $x->cut_off_id)
            ->where('is_complete', 1)->where('is_void', 0)->where('is_account_receivable', 0)->sum('total_cash_amount');

        $arTx = $db->table('transactions')->where($m)->where('is_account_receivable', 1)->where('is_void', 0);
        $arIds = (clone $arTx)->pluck('transaction_id');
        $arCashQ = $db->table('payments')->where($m)->whereIn('transaction_id', $arIds)->where('is_void', 0)
            ->where('payment_type_name', 'Cash')->where('treg', '<=', $x->treg);
        if ($from) $arCashQ->where('treg', '>', $from);
        $arChangeQ = (clone $arTx)->where('is_account_receivable_redeem', 1)->where('account_receivable_redeem_at', '<=', $x->treg);
        if ($from) $arChangeQ->where('account_receivable_redeem_at', '>', $from);
        $chargeCash = (float) $arCashQ->sum('amount') - (float) $arChangeQ->sum('change');

        $payouts = $db->table('payouts')->where($m)->where('cut_off_id', $x->cut_off_id)
            ->get(['payout_id', 'amount', 'reason', 'cashier_name', 'authorize_name', 'treg']);
        $funds = $db->table('cash_funds')->where($m)->where('cut_off_id', $x->cut_off_id)->get(['amount', 'cashier_name', 'treg']);
        $counts = $db->table('safekeepings')->where($m)->where('cut_off_id', $x->cut_off_id)->orderBy('treg')
            ->get(['safekeeping_id', 'amount', 'short_over', 'cashier_name', 'authorize_name', 'is_auto', 'treg']);

        $payoutTotal = (float) $payouts->sum('amount');
        $expected = $cashSales + $chargeCash - $payoutTotal;
        $counted = (float) $counts->sum('amount');

        return [
            'window_from' => $from,
            'cash_sales' => round($cashSales, 2),
            'charge_cash_received' => round($chargeCash, 2),
            'payouts' => round($payoutTotal, 2),
            'expected' => round($expected, 2),
            'counted' => round($counted, 2),
            'short_over_pos' => round((float) ($x->total_short_over ?? 0), 2),
            'short_over_recomputed' => round($counted - $expected, 2),
            'cash_fund' => round((float) $funds->sum('amount'), 2),
            'counts' => $counts,
            'payout_list' => $payouts,
        ];
    }
}
