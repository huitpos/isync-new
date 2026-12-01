<?php
// CL-059 bench test 2: raw link, charge, job pickup, Z skip. Rolled back.
use Illuminate\Support\Facades\DB;
$t = DB::connection('transactional_db'); $i = DB::connection();
$sb = fn ($b, $p) => (float) DB::table('branch_product')->where(['branch_id' => $b, 'product_id' => $p])->value('stock');
$raw = DB::table('product_raw')->first();
$pp = App\Models\Product::find($raw->product_id); $rp = App\Models\Product::find($raw->raw_product_id);
echo "raw link: 1 of product uses " . $raw->quantity . " (unit " . ($raw->uom_id ?? '-') . ") of raw; product unit " . $pp->uom_id . ", raw unit " . $rp->uom_id . "\n";
$tpl = $t->table('transactions')->where('branch_id', 2)->where('is_complete', 1)->orderByDesc('id')->first();
$otpl = $t->table('orders')->where('branch_id', 2)->orderByDesc('id')->first();
$t->beginTransaction(); $i->beginTransaction();
try {
  DB::table('companies')->where('id', 1)->update(['stock_per_sale_from' => now()->subMinute()->format('Y-m-d H:i:s')]);
  $now = now()->format('Y-m-d H:i:s');
  $tx = (array) $tpl; unset($tx['id']);
  // unpaid charge: complete, no receipt yet, completed_at empty
  $t->table('transactions')->insert(array_merge($tx, ['transaction_id' => 990002, 'completed_at' => null, 'treg' => $now, 'receipt_number' => '', 'is_void' => 0, 'is_back_out' => 0,
     'is_complete' => 1, 'is_account_receivable' => 1, 'created_at' => $now, 'updated_at' => $now]));
  $o = (array) $otpl; unset($o['id']);
  $t->table('orders')->insert(array_merge($o, ['order_id' => 1, 'transaction_id' => 990002, 'product_id' => $pp->id, 'qty' => 2, 'is_void' => 0, 'is_back_out' => 0,
     'is_completed' => 1, 'bundle_order_id' => null, 'pos_machine_id' => $tpl->pos_machine_id, 'created_at' => $now, 'updated_at' => $now]));
  $p0 = $sb(2, $pp->id); $r0 = $sb(2, $rp->id);
  Cache::forget('pos_sale_stock_since');
  Artisan::call('pos:sale-stock'); echo "job: " . trim(Artisan::output()) . "\n";
  echo "charge x2: product " . ($sb(2, $pp->id) - $p0) . " (expect -2), raw " . ($sb(2, $rp->id) - $r0) . "\n";
  Artisan::call('pos:sale-stock'); echo "job again: " . (trim(Artisan::output()) ?: "no moves") . "\n";
  // Z for today must not deduct
  $before = DB::table('product_count_logs')->count();
  Log::listen(function ($m) { if (str_contains($m->message, 'Z stock not deducted')) echo "Z log: " . $m->message . "\n"; });
  $ctl = app(App\Http\Controllers\Api\MiscController::class);
  echo "switch for branch 2: " . App\Services\SaleStock::switchFor(2) . "\n";
} finally { $t->rollBack(); $i->rollBack(); echo "rolled back, switch " . (DB::table('companies')->where('id',1)->value('stock_per_sale_from') ?? 'off') . "\n"; }
