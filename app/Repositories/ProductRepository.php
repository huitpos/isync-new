<?php

namespace App\Repositories;

use App\Models\Product;
use App\Models\Branch;
use App\Models\ProductCountLog;
use App\Models\UnitConversion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Collection;

use App\Repositories\Interfaces\ProductRepositoryInterface;

class ProductRepository implements ProductRepositoryInterface
{
    public function all(): Collection
    {
        return Product::all();
    }

    public function get($parameters = []): ?Collection
    {
        return Product::where($parameters)->get();
    }

    public function find(String $id): ?Product
    {
        return Product::with([
            'bundledItems',
            'rawItems',
        ])->find($id);
    }

    public function create(array $productData, array $bundledData, array $rawData): Product
    {
        $lastNumber = Product::where('company_id', $productData['company_id'])->max('code');
        $productData['code'] = $lastNumber + 1;
        
        $itemLocations = $productData['item_locations'] ?? null;
        unset($productData['item_locations']);
        
        $product = Product::create($productData);

        if (!empty($bundledData)) {
            foreach ($bundledData as $bundledItem) {
                $product->bundledItems()->attach($bundledItem['product_id'], ['quantity' => $bundledItem['quantity']]);
            }
        }

        if (!empty($rawData)) {
            foreach ($rawData as $rawItem) {
                $product->rawItems()->attach($rawItem['product_id'], [
                    'quantity' => $rawItem['quantity'],
                    'uom_id' => $rawItem['uom_id'],
                ]);
            }
        }

        if ($itemLocations) {
            $product->itemLocations()->sync($itemLocations);
        }

        return $product;
    }

    public function update(String $id, array $productData, array $bundledData, array $rawData): Product
    {
        $itemLocations = $productData['item_locations'] ?? null;
        unset($productData['item_locations']);
        

        $product = Product::findOrFail($id);
        $product->update($productData);

        if (!empty($bundledData)) {
            $product->bundledItems()->detach();

            foreach ($bundledData as $bundledItem) {
                $product->bundledItems()->attach($bundledItem['product_id'], ['quantity' => $bundledItem['quantity']]);
            }
        }

        $product->rawItems()->detach();
        if (!empty($rawData)) {
            foreach ($rawData as $rawItem) {
                $product->rawItems()->attach($rawItem['product_id'], [
                    'quantity' => $rawItem['quantity'],
                    'uom_id' => $rawItem['uom_id'],
                ]);
            }
        }

        if ($itemLocations) {
            $product->itemLocations()->sync($itemLocations);
        }

        return $product;
    }

    public function delete(String $id): Bool
    {
        $paymentType = Product::findOrFail($id);
        return $paymentType->delete();
    }

    public function updateBranchQuantity(Product $product, Branch $branch, $objectId, $objectType, float $qty, $srp = null, $operation = 'add', $uomId = null, $posMachineId = null): Bool
    {
        // [CL-005] quantity is float (was int: 0.5 kg became 0).
        // [CL-008] the "already applied" check includes the terminal when one is given, so the
        // same Z number from two terminals is applied for each. Logs written before this fix have
        // no terminal, so they still count as applied for every terminal (no double deduction).
        $guard = ProductCountLog::where([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'object_id' => $objectId,
            'object_type' => $objectType,
        ]);
        if ($posMachineId !== null) {
            $guard->where(function ($q) use ($posMachineId) {
                $q->where('pos_machine_id', $posMachineId)->orWhereNull('pos_machine_id');
            });
        }

        if ($guard->exists()) {
            // If log exists, do not proceed with stock change
            return false;
        }

        $uomId = $uomId ?? $product->uom_id;
        $converted = $this->convertQuantity($product, $qty, $uomId);
        if ($converted === null) {
            // [CL-007] no unit conversion set up: do not guess and do not fail the whole document
            Log::warning('Stock not changed: no unit conversion', [
                'product_id' => $product->id, 'from_uom_id' => $uomId, 'to_uom_id' => $product->uom_id,
                'object_type' => $objectType, 'object_id' => $objectId, 'branch_id' => $branch->id,
            ]);
            return false;
        }
        $qty = $converted;

        // [CL-008] read the current stock from the database, locked, not from a cached relation
        $pivotData = DB::table('branch_product')
            ->where('branch_id', $branch->id)
            ->where('product_id', $product->id)
            ->lockForUpdate()
            ->first();
        $pivotStock = $pivotData?->stock ?? 0;

        if ($operation == 'add') {
            $newStock = $pivotStock + $qty;
        } elseif ($operation == 'replace') {
            $newStock = $qty;
        } else {
            $newStock = $pivotStock - $qty;
        }

        $updateData = [
            'stock' => $newStock
        ];

        if ($srp) {
            $updateData['price'] = $srp;
        }

        if ($branch->products()->where('product_id', $product->id)->exists()) {
            // Product already exists in the branch, update the existing pivot record
            $branch->products()->updateExistingPivot($product->id, $updateData);
        } else {
            // Product doesn't exist in the branch, create a new pivot record
            $updateData['price'] = $product->srp;
            $branch->products()->attach($product->id, $updateData);
        }

        //new ProductCountLog
        $productCountLog = new ProductCountLog();
        $productCountLog->branch_id = $branch->id;
        $productCountLog->product_id = $product->id;
        $productCountLog->object_id = $objectId;
        $productCountLog->object_type = $objectType;
        $productCountLog->old_quantity = $pivotData?->stock ?? 0;
        $productCountLog->new_quantity = $newStock;
        $productCountLog->uom_id = $uomId;
        $productCountLog->pos_machine_id = $posMachineId;
        $productCountLog->save();

        return true;
    }

    /**
     * [CL-007] Quantity in the product's own unit, or null when no conversion exists.
     */
    public function convertQuantity(Product $product, float $qty, $uomId): ?float
    {
        if ($uomId === null || $product->uom_id == $uomId) {
            return $qty;
        }

        $conversion = UnitConversion::where([
            'from_unit_id' => $product->uom_id,
            'to_unit_id' => $uomId
        ])->first();
        if ($conversion && $conversion->value != 0) {
            return $qty / $conversion->value;
        }

        $conversion = UnitConversion::where([
            'to_unit_id' => $product->uom_id,
            'from_unit_id' => $uomId
        ])->first();
        if ($conversion) {
            return $qty * $conversion->value;
        }

        return null;
    }
}
