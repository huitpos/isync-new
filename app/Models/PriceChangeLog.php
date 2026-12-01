<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// CL-031: record of every selling-price change (see migration 2026_11_12_000001).
class PriceChangeLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    public static function record(int $productId, ?int $branchId, $old, $new, $cost, $basis, string $source, array $extra = []): void
    {
        if ($old !== null && $new !== null && round((float) $old, 4) == round((float) $new, 4)) {
            return; // not a change
        }
        static::create(array_merge([
            'product_id' => $productId,
            'branch_id' => $branchId,
            'old_price' => $old,
            'new_price' => $new,
            'cost' => $cost,
            'basis_cost' => $basis,
            'source' => $source,
            'user_id' => auth()->id(),
        ], $extra));
    }
}
