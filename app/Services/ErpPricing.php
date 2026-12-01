<?php

namespace App\Services;

use App\Models\PriceChangeLog;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

// CL-094: applying selling prices agreed in the ERP. Rules agreed with Hernando, Nov 14:
//  - the ERP's agreed price wins over the calculated price (it has been approved by the encoder);
//  - a price below the current cost is refused unless the ERP marks it below_cost_ok (clearance / price war);
//  - DOUBLE INCREASE RULE: every agreed price states the base cost it was agreed on. Applying it moves the item's
//    base cost up to that cost, and every branch NOT in the message goes up by the same percentage (the price rule),
//    so no branch is left below the new cost. A DR at that cost later raises nothing again;
//  - a scheduled increase waiting for its time covers a DR at that cost: the DR waits for it (DeliveryPosting).
class ErpPricing
{
    /** Cost a branch price must not go below: the higher of the latest cost and the branch's own cost. */
    public static function floorCost(Product $product, int $branchId): float
    {
        $branchCost = (float) DB::table('branch_product')->where('branch_id', $branchId)->where('product_id', $product->id)->value('cost');
        return max((float) $product->cost, $branchCost);
    }

    public static function branchPrices(int $productId): array
    {
        return DB::table('branch_product')->where('product_id', $productId)->pluck('price', 'branch_id')->map(fn ($p) => (float) $p)->toArray();
    }

    /** Set one branch's price, logged. Returns the old price. */
    public static function setBranchPrice(Product $product, int $branchId, float $price, ?float $basis, string $note): float
    {
        $row = DB::table('branch_product')->where('branch_id', $branchId)->where('product_id', $product->id)->first(['id', 'price', 'cost']);
        $old = (float) $row->price;
        DB::table('branch_product')->where('id', $row->id)->update(['price' => $price, 'updated_at' => now()]); // machines pick it up at next sync
        PriceChangeLog::record($product->id, $branchId, $old, $price, (float) $row->cost, $basis, 'erp', ['note' => mb_substr($note, 0, 250)]);
        return $old;
    }

    /**
     * Move the item's base cost up to $newBasis: SRP and every branch price not in $skipBranchIds go up by the same
     * percentage, rounded up to the peso (the price rule). Returns [branch_id => [old, new]] for branches raised.
     */
    public static function raiseBasis(Product $product, float $newBasis, array $skipBranchIds, string $note): array
    {
        $oldBasis = (float) ($product->price_basis_cost ?? 0) > 0 ? (float) $product->price_basis_cost : (float) $product->cost;
        $changes = [];
        if ($newBasis <= 0 || ($oldBasis > 0 && $newBasis <= $oldBasis)) {
            return $changes;
        }
        if ($oldBasis > 0) {
            $ratio = $newBasis / $oldBasis;
            $up = fn ($price) => ceil(round($price * $ratio, 4));
            if ((float) $product->srp > 0) {
                $new = $up($product->srp);
                PriceChangeLog::record($product->id, null, (float) $product->srp, $new, $newBasis, $newBasis, 'erp', ['note' => mb_substr($note, 0, 250)]);
                $product->srp = $new;
            }
            $rows = DB::table('branch_product')->where('product_id', $product->id)->where('price', '>', 0)
                ->whereNotIn('branch_id', $skipBranchIds)->get(['id', 'branch_id', 'price', 'cost']);
            foreach ($rows as $row) {
                $new = $up($row->price);
                DB::table('branch_product')->where('id', $row->id)->update(['price' => $new, 'updated_at' => now()]);
                PriceChangeLog::record($product->id, (int) $row->branch_id, (float) $row->price, $new, (float) $row->cost, $newBasis, 'erp', ['note' => mb_substr($note, 0, 250)]);
                $changes[(int) $row->branch_id] = [(float) $row->price, $new];
            }
        }
        $product->price_basis_cost = $newBasis;
        $product->save();
        return $changes;
    }

    /** True when a scheduled ERP price for this item, not yet due, was agreed on a base cost at or above $cost. */
    public static function scheduledCovers(int $productId, float $cost): bool
    {
        return DB::table('erp_price_change_items as i')->join('erp_price_changes as c', 'c.id', '=', 'i.erp_price_change_id')
            ->where('c.status', 'scheduled')->where('i.product_id', $productId)->where('i.basis_cost', '>=', round($cost, 4))->exists();
    }

    /** Apply one price-only change now (all its lines). Returns per-line results plus branches raised by the rule. */
    public static function applyChange(int $changeId): array
    {
        return DB::transaction(function () use ($changeId) {
            $change = DB::table('erp_price_changes')->lockForUpdate()->find($changeId);
            if (!$change || $change->status === 'applied') return [];
            $items = DB::table('erp_price_change_items')->where('erp_price_change_id', $changeId)->get();
            $note = 'ERP price ' . $change->erp_reference . ($change->approved_by ? ', approved by ' . $change->approved_by : '') . ($change->reason ? ' - ' . $change->reason : '');
            $raised = [];
            foreach ($items->groupBy('product_id') as $productId => $lines) {
                $product = Product::find($productId);
                $basis = (float) $lines->max('basis_cost');
                if ($basis > 0) {
                    $raised[$productId] = self::raiseBasis($product, $basis, $lines->pluck('branch_id')->map(fn ($b) => (int) $b)->all(), $note . ' (other branches follow the new base cost)');
                }
                foreach ($lines as $l) {
                    $old = self::setBranchPrice($product, (int) $l->branch_id, (float) $l->price, $l->basis_cost !== null ? (float) $l->basis_cost : null, $note);
                    DB::table('erp_price_change_items')->where('id', $l->id)->update(['old_price' => $old, 'applied_price' => $l->price, 'result' => 'applied', 'updated_at' => now()]);
                }
            }
            DB::table('erp_price_changes')->where('id', $changeId)->update(['status' => 'applied', 'applied_at' => now(), 'updated_at' => now()]);
            return $raised;
        });
    }

    /** Scheduled changes whose time has come (run every minute). */
    public static function applyDue(): int
    {
        $ids = DB::table('erp_price_changes')->where('status', 'scheduled')->where('effective_at', '<=', now())->orderBy('effective_at')->pluck('id');
        foreach ($ids as $id) self::applyChange($id);
        return $ids->count();
    }
}
