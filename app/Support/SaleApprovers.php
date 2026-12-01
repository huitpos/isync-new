<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// CL-054: who approved what on a sale - discount, price change, item void, return, P0 sale - from the discount
// records and the machine's audit trail. Used by the Sales Transaction report (screen and Excel).
class SaleApprovers
{
    private const ACTIONS = [
        'ITEM CHANGE PRICE' => 'Price change',
        'ITEM VOID' => 'Item void',
        'ITEM RETURN' => 'Return',
        'ITEM RETURN UNDONE' => 'Return undone',
        'ZERO SALE APPROVED' => 'P0 sale',
        'TRANSACTION APPLY DISCOUNT' => 'Discount',
    ];

    public static function forSale(object $t): string
    {
        $db = DB::connection('transactional_db');
        $m = ['branch_id' => $t->branch_id, 'pos_machine_id' => $t->pos_machine_id, 'transaction_id' => $t->transaction_id];
        $out = [];
        foreach ($db->table('discounts')->where($m)->where('is_void', 0)->get(['authorize_name']) as $d) {
            if ($d->authorize_name) $out['Discount: ' . $d->authorize_name] = true;
        }
        foreach ($db->table('audit_trails')->where($m)->whereIn('action', array_keys(self::ACTIONS))->orderBy('treg')->get(['action', 'authorize_name', 'user_name']) as $a) {
            $who = $a->authorize_name ?: $a->user_name; // no separate approver = the user had the permission himself
            if ($who) $out[self::ACTIONS[$a->action] . ': ' . $who] = true;
        }
        return implode('; ', array_keys($out));
    }
}
