<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Product;
use App\Repositories\Interfaces\ProductRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-091: one place that books a received line into stock, cost and prices - used by the POS's own receiving
// (purchase deliveries) and by receivings sent from the ERP. The rules are Hernando's (CL-014, Nov 10), unchanged:
//  - stock is added;
//  - PRICE: compare the delivery cost with the cost the current prices were based on (products.price_basis_cost).
//    Higher -> company SRP and EVERY branch price go up by the same percentage, rounded UP to the whole peso,
//    and the basis moves up to this cost. Same or lower -> prices and basis stay.
//  - COST: each branch keeps its own actual cost = weighted average of its stock before the delivery and the
//    delivery (zero/negative stock or no old cost -> the delivery cost). products.cost = latest delivery cost.
//  - never sets a selling price equal to cost.
class DeliveryPosting
{
    // returns null when the line was already booked before (nothing changed), else what was done
    /** CL-105: product ids booked more than once by one document once sets are opened into their pieces. */
    public static function overlaps(array $productIds): array
    {
        $count = [];
        foreach ($productIds as $id) {
            $pieces = DB::table('bundle_product')->where('product_id', $id)->pluck('included_product_id')->all();
            foreach ($pieces ?: [$id] as $p) $count[$p] = ($count[$p] ?? 0) + 1;
        }
        return array_keys(array_filter($count, fn ($n) => $n > 1));
    }

    /**
     * CL-110: how a set's cost is shared over its pieces (ERP team's rule, Nov 16). The accessories keep their current
     * cost; the main piece takes what is left of the set cost. No piece marked main = the piece with the highest value.
     * Returns ['main' => product id, 'costs' => [product id => cost per piece unit]] or ['error' => text] when nothing
     * (or less) is left for the main piece - then the set cost is wrong or the accessory costs are, and nothing is booked.
     */
    public static function setCostSplit(Product $set, float $setCost): array
    {
        $pieces = $set->bundledItems()->get();
        if ($pieces->isEmpty()) return ['error' => 'not a set'];
        $main = $pieces->first(fn ($p) => (int) ($p->bundled_item->is_main ?? 0) === 1)
            ?? $pieces->sortByDesc(fn ($p) => (float) $p->cost * (float) $p->bundled_item->quantity)->first();
        $costs = []; $acc = 0.0;
        foreach ($pieces as $p) {
            if ($p->id === $main->id) continue;
            $costs[$p->id] = round(max(0, (float) $p->cost), 4);
            $acc += $costs[$p->id] * (float) $p->bundled_item->quantity;
        }
        $mainQty = (float) $main->bundled_item->quantity;
        $left = $setCost - $acc;
        if ($setCost > 0 && ($mainQty <= 0 || $left <= 0)) {
            return ['error' => 'set ' . $set->code . ': set cost ' . round($setCost, 2) . ' leaves ' . round($left, 2) . ' for the main piece '
                . $main->code . ' after the other pieces at their current cost (' . round($acc, 2) . '). Check the set cost or the piece costs.'];
        }
        $costs[$main->id] = $setCost > 0 ? round($left / $mainQty, 4) : 0; // a free set: all pieces free
        return ['main' => $main->id, 'costs' => $costs];
    }

    /** CL-110: the problem with booking this set at this cost (per the set's own unit), or null. */
    public static function setProblem(Product $set, float $unitPrice, $uomId): ?string
    {
        if (!$set->bundledItems()->exists()) return null;
        $perSet = app(ProductRepositoryInterface::class)->convertQuantity($set, 1, $uomId);
        if ($perSet === null || $perSet <= 0) $perSet = 1;
        return self::setCostSplit($set, $unitPrice / $perSet)['error'] ?? null;
    }

    public static function postLine(Product $product, Branch $branch, $objectId, string $objectType, float $qty, $uomId, float $unitPrice, array $logExtra, string $logLabel, ?float $priceUnitPrice = null, bool $applyPrices = true): ?array
    {
        $repo = app(ProductRepositoryInterface::class);
        // CL-105: a set (item with its pieces listed) has no stock of its own: a delivery of sets is booked as its pieces.
        // CL-110: the pieces are costed by setCostSplit (main piece takes the remainder) and their prices are NOT touched;
        // the price rule runs on the set itself (its SRP and branch prices follow the set cost).
        $pieces = $product->bundledItems()->get();
        if ($pieces->isNotEmpty()) {
            $perSet = $repo->convertQuantity($product, 1, $uomId);
            if ($perSet === null || $perSet <= 0) $perSet = 1;
            $sets = (float) $qty * $perSet;
            $setCost = round($unitPrice / $perSet, 4);
            $setPriceCost = $priceUnitPrice !== null && $priceUnitPrice > 0 ? round($priceUnitPrice / $perSet, 4) : $setCost;
            $split = self::setCostSplit($product, $setCost);
            if (isset($split['error'])) throw new \RuntimeException($split['error']);
            $out = ['stock_added' => true, 'cost_applied' => true, 'set' => true, 'unit_cost' => $setCost, 'price_cost' => $setPriceCost,
                'main_piece_id' => $split['main'], 'prices_raised' => false, 'pieces' => []];
            $any = false;
            foreach ($pieces as $piece) {
                $n = (float) $piece->bundled_item->quantity;
                $pieceCost = $split['costs'][$piece->id];
                $r = self::postLine($piece, $branch, $objectId, $objectType, $sets * $n, $piece->uom_id, $pieceCost, $logExtra, $logLabel, null, false);
                $any = $any || $r !== null;
                $out['pieces'][] = ['product_id' => $piece->id, 'main' => $piece->id === $split['main'], 'qty' => $sets * $n, 'unit_cost' => $pieceCost, 'result' => $r];
            }
            if (!$any) return null; // booked before
            self::priceRule($product, $setPriceCost, $setCost, $logExtra, $logLabel, $objectId, $out);
            if ($setCost > 0) $product->cost = $setCost;
            $product->save();
            DB::table('branch_product')->where('branch_id', $branch->id)->where('product_id', $product->id)
                ->update(['cost' => $setCost, 'updated_at' => now()]); // a set's branch cost = its latest cost (it has no stock)
            return $out;
        }
        $before = DB::table('branch_product')->where('branch_id', $branch->id)->where('product_id', $product->id)->first();

        $applied = $repo->updateBranchQuantity($product, $branch, $objectId, $objectType, $qty, null, 'add', $uomId);
        if (!$applied) {
            return null; // already applied before
        }

        // cost and quantity per unit of the product's own unit (a delivery may be in another unit)
        $perUnit = $repo->convertQuantity($product, 1, $uomId);
        if ($perUnit === null || $perUnit <= 0) {
            Log::warning('Delivery cost not applied: no unit conversion', [
                $logLabel => $objectId, 'product_id' => $product->id, 'uom_id' => $uomId,
            ]);
            return ['stock_added' => true, 'cost_applied' => false];
        }
        $newCost = round($unitPrice / $perUnit, 4);
        // CL-095: prices follow the PAID unit cost when the ERP sends one (free goods lower the average cost of the
        // delivery, but prices were agreed on the paid cost); stock value uses the average ($newCost)
        $priceCost = $priceUnitPrice !== null && $priceUnitPrice > 0 ? round($priceUnitPrice / $perUnit, 4) : $newCost;
        $receivedQty = (float) $qty * $perUnit;
        $result = ['stock_added' => true, 'cost_applied' => true, 'unit_cost' => $newCost, 'price_cost' => $priceCost, 'old_branch_cost' => (float) ($before->cost ?? 0), 'prices_raised' => false];

        // price (CL-110: not for a piece booked as part of a set)
        if ($applyPrices) {
            self::priceRule($product, $priceCost, $newCost, $logExtra, $logLabel, $objectId, $result);
        }

        // cost: branch weighted average
        $oldStock = (float) ($before->stock ?? 0);
        $oldBranchCost = (float) ($before->cost ?? 0);
        if ($oldStock > 0 && $oldBranchCost > 0) {
            $branchCost = round(($oldStock * $oldBranchCost + $receivedQty * $newCost) / ($oldStock + $receivedQty), 4);
        } else {
            $branchCost = $newCost;
        }

        // CL-098: free goods (cost 0) lower the branch average cost but never replace the latest paid cost
        if ($newCost > 0) {
            $product->cost = $newCost;
        } else {
            $result['free_goods'] = true;
        }
        $product->save();

        DB::table('branch_product')
            ->where('branch_id', $branch->id)
            ->where('product_id', $product->id)
            ->update(['cost' => $branchCost, 'updated_at' => now()]);
        $result['new_branch_cost'] = $branchCost;
        return $result;
    }

    /** The price rule (CL-014/CL-094/CL-098), on one item: raises SRP and branch prices when the cost is above the base cost.
     *  Changes $product (srp, price_basis_cost) without saving; branch prices are written. */
    private static function priceRule(Product $product, float $priceCost, float $newCost, array $logExtra, string $logLabel, $objectId, array &$result): void
    {
        $basis = (float) ($product->price_basis_cost ?? 0) > 0 ? (float) $product->price_basis_cost : (float) $product->cost;
        // CL-094: a scheduled ERP price agreed on this cost (or higher) is waiting for its time: the DR waits for it
        $waits = $basis > 0 && $priceCost > $basis && \App\Services\ErpPricing::scheduledCovers($product->id, $priceCost);
        if ($waits) {
            $result['price_waits_for_scheduled'] = true;
        }
        if ($basis > 0 && $priceCost > $basis && !$waits) {
            $ratio = $priceCost / $basis;
            $up = fn($price) => ceil(round($price * $ratio, 4));
            $priceChanges = [];

            if ((float) $product->srp > 0) {
                $priceChanges['company'] = [(float) $product->srp, $up($product->srp)];
                \App\Models\PriceChangeLog::record($product->id, null, $priceChanges['company'][0], $priceChanges['company'][1], $newCost, $priceCost, 'receiving', $logExtra); // CL-031
                $product->srp = $priceChanges['company'][1];
            }

            $rows = DB::table('branch_product')->where('product_id', $product->id)->where('price', '>', 0)->get();
            foreach ($rows as $row) {
                $newPrice = $up($row->price);
                DB::table('branch_product')->where('id', $row->id)->update(['price' => $newPrice, 'updated_at' => now()]);
                $priceChanges['branch_' . $row->branch_id] = [(float) $row->price, $newPrice];
                \App\Models\PriceChangeLog::record($product->id, $row->branch_id, (float) $row->price, $newPrice, $newCost, $priceCost, 'receiving', $logExtra); // CL-031
            }

            Log::info('Delivery raised selling prices', [
                $logLabel => $objectId, 'product_id' => $product->id,
                'basis_cost' => $basis, 'new_cost' => $newCost, 'price_cost' => $priceCost, 'changes' => $priceChanges,
            ]);
            $product->price_basis_cost = $priceCost;
            $result['prices_raised'] = true;
            $result['price_changes'] = $priceChanges;
        } elseif ($basis <= 0 && $priceCost > 0) { // CL-098: a free item never sets a base cost of 0
            $product->price_basis_cost = $priceCost;
        }

    }
}
