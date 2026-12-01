<?php
// CL-059 bench test: fake sale lines, everything rolled back at the end.
use Illuminate\Support\Facades\DB;
$t = DB::connection('transactional_db'); $i = DB::connection();
$stock = app(App\Services\SaleStock::class);
$sb = fn ($b, $p) => (float) DB::table('branch_product')->where(['branch_id' => $b, 'product_id' => $p])->value('stock');
echo "bundles: " . DB::table('bundle_product')->count() . ", raw links: " . DB::table('product_raw')->count() . "\n";
$tpl = $t->table('transactions')->where('branch_id', 2)->where('is_complete', 1)->where('is_void', 0)->orderByDesc('id')->first();
$otpl = $t->table('orders')->where('branch_id', 2)->orderByDesc('id')->first();
$prod = DB::table('branch_product')->where('branch_id', 2)->value('product_id');
$bundle = DB::table('bundle_product')->first();
$t->beginTransaction(); $i->beginTransaction();
try {
  DB::table('companies')->where('id', 1)->update(['stock_per_sale_from' => now()->subMinute()->format('Y-m-d H:i:s')]);
  $txId = 990001; $now = now()->format('Y-m-d H:i:s');
  $tx = (array) $tpl; unset($tx['id']);
  $tx = array_merge($tx, ['transaction_id' => $txId, 'completed_at' => $now, 'treg' => $now, 'is_void' => 0, 'is_back_out' => 0, 'is_complete' => 1, 'is_account_receivable' => 0, 'created_at' => $now, 'updated_at' => $now]);
  $t->table('transactions')->insert($tx);
  $mk = function ($orderId, $pid, $qty, $extra = []) use ($otpl, $txId, $now, $t) {
    $o = (array) $otpl; unset($o['id']);
    $t->table('orders')->insert(array_merge($o, ['order_id' => $orderId, 'transaction_id' => $txId, 'product_id' => $pid, 'qty' => $qty, 'is_void' => 0, 'is_back_out' => 0,
      'is_completed' => 1, 'bundle_order_id' => null, 'is_return' => 0, 'pos_machine_id' => $GLOBALS['m'], 'created_at' => $now, 'updated_at' => $now], $extra));
  };
  $GLOBALS['m'] = $tpl->pos_machine_id;
  $mk(1, $prod, 2);                       // plain line, 2 pcs
  $mk(2, $prod, -1, ['is_return' => 1]);  // return line, 1 pc back
  $mk(3, $prod, 5, ['bundle_order_id' => 9]); // bundle content line: must be skipped
  $mk(1, $prod, 2);                       // same line uploaded twice: counts once
  $s0 = $sb(2, $prod);
  $txo = $t->table('transactions')->where(['transaction_id' => $txId, 'branch_id' => 2])->first();
  echo "1st run moves: " . $stock->syncTransaction($txo) . " | stock " . $s0 . " -> " . $sb(2, $prod) . " (expect -1)\n";
  echo "2nd run moves: " . $stock->syncTransaction($txo) . " (expect 0) | stock " . $sb(2, $prod) . "\n";
  $t->table('orders')->where(['transaction_id' => $txId, 'order_id' => 1])->update(['is_void' => 1]);
  echo "void line 1, moves: " . $stock->syncTransaction($txo) . " | stock " . $sb(2, $prod) . " (expect " . ($s0 + 1) . ")\n";
  $t->table('transactions')->where(['transaction_id' => $txId])->update(['is_void' => 1]);
  $txo = $t->table('transactions')->where(['transaction_id' => $txId, 'branch_id' => 2])->first();
  echo "void sale, moves: " . $stock->syncTransaction($txo) . " | stock " . $sb(2, $prod) . " (expect " . $s0 . ")\n";
  echo "again, moves: " . $stock->syncTransaction($txo) . " (expect 0)\n";
  echo "history rows: " . DB::table('product_count_logs')->where('object_type', 'like', 'sale_orders%')->where('created_at', '>=', $now)->count() . " (expect 4)\n";
  if ($bundle) {
    $t->table('transactions')->where(['transaction_id' => $txId])->update(['is_void' => 0]);
    $txo = $t->table('transactions')->where(['transaction_id' => $txId, 'branch_id' => 2])->first();
    $mk(7, $bundle->product_id, 3);
    $c0 = $sb(2, $bundle->included_product_id); $p0 = $sb(2, $bundle->product_id);
    $stock->syncTransaction($txo);
    echo "bundle x3: bundle " . ($sb(2, $bundle->product_id) - $p0) . " (expect -3), content " . ($sb(2, $bundle->included_product_id) - $c0) . " (expect " . (-3 * $bundle->quantity) . ")\n";
  }
  // Z for a switched-on day must not deduct
  $zLog = DB::table('product_count_logs')->where('object_type', 'end_of_days')->count();
  echo "job: "; Artisan::call('pos:sale-stock', ['--full' => true]); echo trim(Artisan::output()) ?: "no moves", "\n";
} finally { $t->rollBack(); $i->rollBack(); DB::table('companies')->where('id',1)->value('stock_per_sale_from') === null ? print("rolled back, switch off\n") : print("CHECK SWITCH\n"); }
