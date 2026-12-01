<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// CL-055: payments per payment type for a set of X readings of ONE machine, as money actually kept:
// - each payment line counted once (even if saved twice), voided lines left out;
// - CASH is net of change: a cash payment records the amount HANDED OVER (P10,000 for a P9,105 sale), the change
//   given back (P895) is on the sale, so it is taken off here. The printed X/Z already did this; the server's
//   Z/X reports and the ERP API added the handed-over amount, so their "Cash" exceeded sales.
// Returns [payment_type_id => amount].
class PaymentSplit
{
    public static function byType($branchId, $machineId, $cutOffIds): array
    {
        $cutOffIds = collect($cutOffIds)->values()->all();
        if (!$cutOffIds) return [];
        $db = DB::connection('transactional_db');
        $m = ['branch_id' => $branchId, 'pos_machine_id' => $machineId];

        $lines = $db->query()->fromSub(
            $db->table('payments')->where($m)->where('is_void', false)->whereIn('cut_off_id', $cutOffIds)
                ->groupBy('payment_id', 'payment_type_id', 'payment_type_name', 'transaction_id')
                ->select('payment_type_id', 'payment_type_name', 'transaction_id', DB::raw('MAX(amount) amount')), 'p')->get();

        $out = [];
        $cashByTx = []; $cashTypeId = null;
        foreach ($lines as $l) {
            $out[$l->payment_type_id] = ($out[$l->payment_type_id] ?? 0) + (float) $l->amount;
            if (strcasecmp(trim((string) $l->payment_type_name), 'Cash') === 0) {
                $cashTypeId = $l->payment_type_id;
                $cashByTx[$l->transaction_id] = ($cashByTx[$l->transaction_id] ?? 0) + (float) $l->amount;
            }
        }
        if ($cashTypeId !== null && $cashByTx) {
            $change = $db->table('transactions')->where($m)->whereIn('transaction_id', array_keys($cashByTx))
                ->where('is_void', false)->pluck('change', 'transaction_id');
            foreach ($cashByTx as $tx => $cash) {
                $c = (float) ($change[$tx] ?? 0);
                if ($c > 0) $out[$cashTypeId] -= min($c, $cash); // change is given out of the cash handed over
            }
        }
        return array_map(fn ($v) => round($v, 2), $out);
    }
}
