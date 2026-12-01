<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Product;
use App\Repositories\ProductRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-059: real-time stock - each sold line moves the branch stock when it reaches the server.
// For every line it compares "should be deducted" with "already deducted" and applies only the difference:
//   completed sale or charge, line not voided/backed out -> deduct (a return line has a minus qty -> adds back)
//   sale or line voided / backed out afterwards           -> put back what was deducted
// Moves go through ProductRepository::updateBranchQuantity, so each is logged in the stock history and can only
// happen once per line ("sale_orders" / "sale_orders_revert", per machine). Bundles and kilo->sack links are
// moved the same way the Z does it (CL-007/CL-008).
class SaleStock
{
    public const SALE = 'sale_orders';
    public const REVERT = 'sale_orders_revert';

    public function __construct(private ProductRepository $products) {}

    // [product, qty in that product's own unit] for one sold line, including bundle contents and linked raw items
    public function components(Product $product, float $qty, array $ctx = []): array
    {
        // CL-105: a set with its pieces listed has no stock of its own: selling it moves only its pieces
        $out = $product->bundledItems->isNotEmpty() ? [] : [[$product, $qty, $product->uom_id]];
        foreach ($product->bundledItems as $b) {
            $out[] = [$b, $qty * (float) $b->bundled_item->quantity, $b->uom_id];
        }
        foreach ($product->rawItems as $raw) {
            $linkQty = $qty * (float) $raw->raw_item->quantity;
            $converted = $this->products->convertQuantity($raw, $linkQty, $raw->raw_item->uom_id ?? $raw->uom_id);
            if ($converted === null) {
                Log::warning('Sale stock: raw item not moved, no unit conversion', $ctx + ['product_id' => $product->id, 'raw_product_id' => $raw->id]);
                continue;
            }
            $out[] = [$raw, $converted, $raw->uom_id];
        }
        // one move per product per line (a product can appear both in a bundle and as a raw link)
        $byId = [];
        foreach ($out as [$p, $q, $uom]) {
            if (isset($byId[$p->id])) $byId[$p->id][1] += $q; else $byId[$p->id] = [$p, $q, $uom];
        }
        return array_values($byId);
    }

    // Bring one transaction's lines in line with what they should have moved. Returns number of moves made.
    public function syncTransaction(object $tx): int
    {
        $db = DB::connection('transactional_db');
        $branch = Branch::find($tx->branch_id);
        if (!$branch) return 0;
        $txValid = (int) $tx->is_complete === 1 && !(int) $tx->is_void && !(int) ($tx->is_back_out ?? 0);
        // One row per sold line. Bundle contents arrive as their own lines (bundle_order_id set): they are skipped
        // here and moved through the bundle, exactly like the Z. A line uploaded twice counts once; its stock-history
        // reference is the server's first row id for that line, so a reinstalled machine reusing a local number
        // cannot be mistaken for an old sale.
        $orders = $db->table('orders')->where(['branch_id' => $tx->branch_id, 'pos_machine_id' => $tx->pos_machine_id, 'transaction_id' => $tx->transaction_id])
            ->where(fn ($q) => $q->whereNull('bundle_order_id')->orWhere('bundle_order_id', 0))
            ->selectRaw('MIN(id) AS ref, order_id, MAX(product_id) AS product_id, MAX(qty) AS qty, MAX(is_void) AS is_void, MAX(is_back_out) AS is_back_out, MAX(is_completed) AS is_completed')
            ->groupBy('order_id')->get();
        $moves = 0;
        foreach ($orders as $o) {
            $qty = (float) $o->qty;
            $product = $o->product_id ? Product::find($o->product_id) : null;
            if (!$product || $qty == 0) continue;
            $want = $txValid && (int) $o->is_completed === 1 && !(int) $o->is_void && !(int) $o->is_back_out;
            $log = fn ($type) => DB::table('product_count_logs')->where(['branch_id' => $tx->branch_id, 'product_id' => $product->id,
                'object_id' => $o->ref, 'object_type' => $type, 'pos_machine_id' => $tx->pos_machine_id])->exists();
            $done = $log(self::SALE);
            $undone = $log(self::REVERT);
            $ctx = ['branch_id' => $tx->branch_id, 'pos_machine_id' => $tx->pos_machine_id, 'transaction_id' => $tx->transaction_id, 'order_id' => $o->order_id];
            $type = null; $op = null;
            if ($want && !$done) { $type = self::SALE; $op = 'subtract'; }
            elseif (!$want && $done && !$undone) { $type = self::REVERT; $op = 'add'; }
            if (!$type) continue;
            // all products of one line move together or not at all
            DB::transaction(function () use (&$moves, $product, $qty, $ctx, $branch, $o, $type, $op, $tx) {
                foreach ($this->components($product, $qty, $ctx) as [$p, $q, $uom]) {
                    $moves += (int) $this->products->updateBranchQuantity($p, $branch, $o->ref, $type, $q, null, $op, $uom, $tx->pos_machine_id);
                }
            });
        }
        return $moves;
    }

    // switch moment for a branch's company (null = per-sale stock not on)
    public static function switchFor(int $branchId): ?string
    {
        static $cache = [];
        if (!array_key_exists($branchId, $cache)) {
            $cache[$branchId] = DB::table('branches')->join('companies', 'companies.id', '=', 'branches.company_id')
                ->where('branches.id', $branchId)->value('companies.stock_per_sale_from');
        }
        return $cache[$branchId];
    }
}
