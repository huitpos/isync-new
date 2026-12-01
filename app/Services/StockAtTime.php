<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

// CL-106: stock moves of one item at one branch that HAPPENED after a given time (count-time rule).
// A sale counts by when it was paid (or voided / backed out), not when its machine uploaded it, so an offline machine
// uploading after the count does not make its earlier sales look like later ones. Other moves count by booking time.
class StockAtTime
{
    public static function movesAfter(int $branchId, int $productId, string $time): float
    {
        $logs = DB::table('product_count_logs')->where('branch_id', $branchId)->where('product_id', $productId)
            ->where(function ($q) use ($time) {
                // sales booked before the time cannot have happened after it; everything booked after may
                $q->where('created_at', '>', $time);
            })
            ->get(['object_id', 'object_type', 'old_quantity', 'new_quantity', 'created_at']);
        $sum = 0.0;
        foreach ($logs as $l) {
            $when = $l->created_at;
            if ($l->object_type === SaleStock::SALE || $l->object_type === SaleStock::REVERT) {
                $o = DB::connection('transactional_db')->table('orders as o')->leftJoin('transactions as t', 't.id', '=', 'o.transaction_id')
                    ->where('o.id', $l->object_id)->first(['o.completed_at', 'o.void_at', 't.completed_at as t_completed', 't.void_at as t_void', 't.backout_at as t_backout']);
                if ($o) {
                    $when = $l->object_type === SaleStock::SALE
                        ? ($o->completed_at ?? $o->t_completed ?? $when)
                        : ($o->void_at ?? $o->t_void ?? $o->t_backout ?? $when);
                }
            }
            if ($l->object_type === 'erp_counts') {
                // a count's adjustment belongs to the moment the goods were counted, not when it was booked
                $when = DB::table('erp_count_items')->where('erp_count_id', $l->object_id)->where('product_id', $productId)->value('counted_at') ?? $when;
            } elseif ($l->object_type === 'product_physical_counts') {
                $when = DB::table('product_physical_counts')->where('id', $l->object_id)->value('counted_at') ?? $when; // CL-108
            }
            if ($when > $time) $sum += (float) $l->new_quantity - (float) $l->old_quantity;
        }
        return $sum;
    }
}
