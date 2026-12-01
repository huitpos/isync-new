<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Product;
use App\Repositories\Interfaces\ProductRepositoryInterface;
use Illuminate\Support\Facades\DB;

// CL-107: stock in/out for ERP movements, through the same stock routine as every other move (one log per item per
// document; a document applied twice changes nothing the second time).
class ErpStock
{
    public static function row(int $branchId, int $productId): ?object
    {
        return DB::table('branch_product')->where('branch_id', $branchId)->where('product_id', $productId)->lockForUpdate()->first(['stock', 'cost']);
    }

    /** Take qty (selling unit) out. Returns [before, after] or null when already applied. */
    public static function out(Product $p, Branch $b, int $docId, string $type, float $qty): ?array
    {
        $before = (float) (self::row($b->id, $p->id)->stock ?? 0);
        if (!app(ProductRepositoryInterface::class)->updateBranchQuantity($p, $b, $docId, $type, $qty, null, 'subtract')) return null;
        return [$before, round($before - $qty, 4)];
    }

    /** Put qty in at unitCost; the branch cost becomes the weighted average (same rule as receiving and POS transfers). */
    public static function in(Product $p, Branch $b, int $docId, string $type, float $qty, float $unitCost): ?array
    {
        $row = self::row($b->id, $p->id);
        $oldStock = (float) ($row->stock ?? 0); $oldCost = (float) ($row->cost ?? 0);
        if (!app(ProductRepositoryInterface::class)->updateBranchQuantity($p, $b, $docId, $type, $qty, null, 'add')) return null;
        if ($unitCost > 0) {
            $newCost = ($oldStock > 0 && $oldCost > 0) ? round(($oldStock * $oldCost + $qty * $unitCost) / ($oldStock + $qty), 4) : round($unitCost, 4);
            DB::table('branch_product')->where('branch_id', $b->id)->where('product_id', $p->id)->update(['cost' => $newCost, 'updated_at' => now()]);
        }
        return [$oldStock, round($oldStock + $qty, 4)];
    }

    public static function cost(Product $p, int $branchId): float
    {
        $c = (float) DB::table('branch_product')->where('branch_id', $branchId)->where('product_id', $p->id)->value('cost');
        return $c > 0 ? $c : (float) $p->cost;
    }
}
