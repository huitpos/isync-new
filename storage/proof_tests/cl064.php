<?php
use Illuminate\Support\Facades\DB;
Artisan::call('pos:z-stock-check'); echo "Z check: " . (trim(Artisan::output()) ?: 'nothing to check') . "\n";
foreach (DB::table('z_stock_checks')->get() as $c) echo " stored: branch $c->branch_id Z $c->end_of_day_id matched=" . $c->matched . " items=$c->items_checked " . ($c->differences ?? '') . "\n";
// a sale whose stock move is missing must show up
DB::beginTransaction();
try {
  $zrow = DB::connection('transactional_db')->table('end_of_days')->where(['branch_id' => 3, 'pos_machine_id' => 6, 'end_of_day_id' => 1])->value('id');
  DB::table('product_count_logs')->where(['branch_id' => 3, 'object_type' => 'sale_orders', 'product_id' => 95])->delete();
  Artisan::call('pos:z-stock-check', ['--z' => $zrow]); echo "with a missing move: " . trim(Artisan::output()) . " | " . DB::table('z_stock_checks')->where('end_of_day_row_id', $zrow)->value('differences') . "\n";
} finally { DB::rollBack(); }
echo "after rollback: matched=" . DB::table('z_stock_checks')->where('branch_id', 3)->value('matched') . "\n";
// hourly summary figures for H2 Nov 12
$x = new App\Exports\HourlySalesSummaryExport(3, '2026-11-12', '2026-11-12');
$r = new ReflectionObject($x); foreach (['daySummary', 'totals'] as $prop) { if ($r->hasProperty($prop)) { $p = $r->getProperty($prop); $p->setAccessible(true); } }
$x->collection();
$p = $r->getProperty('totals'); $p->setAccessible(true); $t = $p->getValue($x);
echo "hourly summary H2: " . json_encode(array_intersect_key($t, array_flip(['transactions','gross_sales','net_sales','cash_sales','mobile_sales','online_sales','ar_sales']))) . "\n";
