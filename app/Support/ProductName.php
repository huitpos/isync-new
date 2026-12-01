<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// CL-093: items can be created in the ERP and in the POS (Hernando Nov 14), so stop near-copies at the POS:
// "Neltex Solvent Cement 100 cc" and "Neltex Solvent Cement 100cc" are the same item. Names are compared with
// case, spaces and punctuation ignored.
class ProductName
{
    public static function key(?string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $name));
    }

    /** The existing product whose name matches once spaces/punctuation are ignored, or null. */
    public static function sameAs(int $companyId, ?string $name, $exceptId = null): ?object
    {
        $key = self::key($name);
        if ($key === '') return null;
        $q = DB::table('products')->where('company_id', $companyId);
        if ($exceptId) $q->where('id', '<>', (int) $exceptId);
        foreach ($q->get(['id', 'code', 'name']) as $p) { // ~9k rows, only when an item is saved
            if (self::key($p->name) === $key) return $p;
        }
        return null;
    }

    /** Validation closure for the product form. */
    public static function rule(int $companyId, $exceptId = null): \Closure
    {
        return function ($attribute, $value, $fail) use ($companyId, $exceptId) {
            $p = self::sameAs($companyId, $value, $exceptId);
            if ($p) $fail('This item already exists as "' . $p->name . '" (code ' . $p->code . '). Use that item instead of creating a copy.');
        };
    }
}
