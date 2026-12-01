<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// CL-087: which discount types go into each BIR discount book. The books used fixed type numbers (4, 5, 11, 29) from
// the original developer's own setup, so on other databases they listed the wrong sales (e.g. a manual discount in the
// Senior book). Now each book finds the company's own discount types by what they are (their name).
class DiscountBook
{
    private const PATTERNS = [
        'senior' => ['%senior%', '%osca%'],
        'pwd' => ['%pwd%', '%disab%'],
        'solo_parent' => ['%solo%parent%'],
        'naac' => ['%athlete%', '%coach%', '%naac%'],
    ];

    public static function typeIds(string $book, int $companyId): array
    {
        return DB::table('discount_types')->where('company_id', $companyId)
            ->where(function ($q) use ($book) {
                foreach (self::PATTERNS[$book] as $p) $q->orWhereRaw('LOWER(name) LIKE ?', [$p]);
            })->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    public static function forBranch(string $book, $branchId): array
    {
        $companyId = (int) DB::table('branches')->where('id', $branchId)->value('company_id');
        return self::typeIds($book, $companyId);
    }
}
