<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// CL-056: one Item Sales query for the company screen, the branch screen and the Excel download (was copied 3x).
// Fixes: (1) returns were left out, so returned goods stayed "sold" -> return lines now count (their qty/amount
// are negative, as on the Z); (2) the join to discount lines (voided ones included) repeated an item once per
// discount line -> discounts are summed per item first, voided ones left out; (3) "Selling Price"/"Item Cost"
// were the COMPANY SRP and cost -> now the branch's own price and cost (company values if the branch has none);
// (4) values are passed as parameters, not pasted into the SQL text.
class ItemSales
{
    public static function rows(int $branchId, string $startDate, string $endDate): array
    {
        $t = DB::connection('transactional_db')->getDatabaseName();
        $sql = "SELECT
                    o.product_id,
                    p.name AS product_name,
                    p.sku,
                    MAX(COALESCE(bp.cost, p.cost)) AS cost,
                    MAX(COALESCE(bp.price, p.srp)) AS srp,
                    d.name AS department,
                    SUM(o.gross) AS gross,
                    SUM(o.qty) AS qty,
                    SUM(COALESCE(dd.disc, 0)) AS discount,
                    SUM(o.total) AS net,
                    SUM(CASE WHEN o.is_return = 1 THEN o.qty ELSE 0 END) AS returned_qty
                FROM `$t`.transactions tr
                INNER JOIN `$t`.orders o ON tr.transaction_id = o.transaction_id
                    AND tr.branch_id = o.branch_id AND tr.pos_machine_id = o.pos_machine_id
                    AND o.is_void = FALSE AND o.is_completed = TRUE AND o.is_back_out = FALSE
                LEFT JOIN (SELECT order_id, branch_id, pos_machine_id, SUM(discount_amount) AS disc
                           FROM `$t`.discount_details WHERE is_void = FALSE
                           GROUP BY order_id, branch_id, pos_machine_id) dd
                    ON dd.order_id = o.order_id AND dd.branch_id = o.branch_id AND dd.pos_machine_id = o.pos_machine_id
                INNER JOIN isync.products p ON o.product_id = p.id
                INNER JOIN isync.departments d ON p.department_id = d.id
                LEFT JOIN isync.branch_product bp ON bp.product_id = p.id AND bp.branch_id = tr.branch_id
                WHERE tr.is_complete = TRUE AND tr.branch_id = ? AND tr.is_void = FALSE AND tr.is_back_out = FALSE
                    AND NOT (tr.is_account_receivable = 1 AND tr.is_account_receivable_redeem = 0)  -- CL-061: unpaid charge not sold yet
                    AND COALESCE(tr.completed_at, tr.treg) BETWEEN ? AND ?  -- CL-058: day the sale was completed
                GROUP BY o.product_id, p.name, p.sku, d.name";
        return DB::select($sql, [$branchId, $startDate, $endDate]);
    }
}
