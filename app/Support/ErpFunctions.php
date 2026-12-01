<?php

namespace App\Support;

// CL-103: per-function switch "done in the POS" / "done in the ERP" (Hernando Nov 15: a simple list like the printer
// settings). A function set to the ERP has its back-office saving locked for that company; the ERP link keeps working.
// Clients without an ERP leave everything on the POS (the default) and nothing changes for them.
class ErpFunctions
{
    public const LIST = [
        'purchasing' => 'Purchase requests and purchase orders',
        'receiving' => 'Receiving (deliveries)',
        'prices' => 'Price changes (company SRP and branch prices)',
        'items' => 'New items and product import',
        'counts' => 'Physical counts',
        'transfers' => 'Stock transfers',
        'adjustments' => 'Damages, disposals and supplier returns',
    ];

    public static function all($company): array
    {
        $raw = $company->erp_functions ?? null;
        $set = is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);
        return array_map(fn ($k) => !empty($set[$k]), array_combine(array_keys(self::LIST), array_keys(self::LIST)));
    }

    public static function inErp($company, string $function): bool
    {
        return $company ? (self::all($company)[$function] ?? false) : false;
    }

    public static function message(string $function): string
    {
        return self::LIST[$function] . ' are done in the ERP for this company, so they cannot be saved here. Nothing was changed. (Settings → ERP API Key → Done in the ERP)';
    }
}
