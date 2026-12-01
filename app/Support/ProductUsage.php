<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// CL-122: has this item ever been used in iSync? Shown on the back-office item page so staff can judge before
// making an item inactive. "Never used" only means never used IN iSync (history starts when a branch went on iSync).
class ProductUsage
{
    private const DOCUMENTS = [
        'purchase_order_items' => 'purchase orders', 'purchase_delivery_items' => 'deliveries', 'erp_receiving_items' => 'ERP receivings',
        'stock_transfer_request_items' => 'transfer requests', 'product_physical_count_items' => 'counts', 'product_disposal_items' => 'disposals',
    ];

    public static function of($product): array
    {
        $id = (int) $product->id;
        $sales = DB::connection('transactional_db')->table('orders')->where('product_id', $id)->where('is_void', 0)->where('is_back_out', 0)
            ->selectRaw('count(*) n, max(treg) last')->first();
        $moves = DB::table('product_count_logs')->where('product_id', $id)->selectRaw('count(*) n, max(created_at) last')->first();
        $docs = [];
        foreach (self::DOCUMENTS as $table => $label) {
            if (!Schema::hasColumn($table, 'product_id')) continue;
            $n = DB::table($table)->where('product_id', $id)->count();
            if ($n) $docs[$label] = $n;
        }
        $setOf = DB::table('bundle_product as b')->join('products as s', 's.id', '=', 'b.product_id')->where('b.included_product_id', $id)->pluck('s.code')->all();
        $isSet = DB::table('bundle_product')->where('product_id', $id)->exists();
        $used = $sales->n > 0 || $moves->n > 0 || $docs || $setOf || $isSet || !empty($product->erp_item_id);
        return [
            'used' => $used,
            'sales' => (int) $sales->n, 'last_sale' => $sales->last,
            'moves' => (int) $moves->n, 'last_move' => $moves->last,
            'documents' => $docs, 'piece_of_sets' => $setOf, 'is_set' => $isSet, 'erp' => !empty($product->erp_item_id),
        ];
    }
}
