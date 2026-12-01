<?php
// CL-066 transfer test H6 (2) -> H2 (3), everything rolled back
use Illuminate\Support\Facades\DB;
$u = App\Models\User::find(2); auth()->login($u);
$co = App\Models\Company::find(1); $h6 = App\Models\Branch::find(2); $h2 = App\Models\Branch::find(3);
$st = fn ($b, $p) => (float) DB::table('branch_product')->where(['branch_id' => $b, 'product_id' => $p])->value('stock');
$p = App\Models\Product::find(8940); // PROOF SACK ITEM
$call = function ($ctrl, $branch, $id, $data) use ($co) {
  $r = Illuminate\Http\Request::create('/x', 'PUT', $data); $r->attributes->set('company', $co); $r->attributes->set('branch', $branch);
  app()->instance('request', $r); session()->forget(['error', 'success']);
  $resp = app($ctrl)->update($r, $co->slug, $branch->slug, (string) $id);
  return session('error') ?? (method_exists($resp, 'getSession') && $resp->getSession() ? ($resp->getSession()->get('error') ?? 'ok') : 'ok');
};
DB::beginTransaction();
try {
  DB::statement('SET FOREIGN_KEY_CHECKS=0');
  DB::table('branch_product')->where(['branch_id'=>3,'product_id'=>8940])->update(['stock'=>10,'cost'=>5]); // CL-067 test: H2 has 10 at cost 5
  $stoId = DB::table('stock_transfer_orders')->insertGetId(['source_branch_id' => 2, 'destination_branch_id' => 3, 'department_id' => 1, 'delivery_location_id' => 2,
     'stock_transfer_request_id' => 0, 'sto_number' => 'STOTEST', 'status' => 'pending', 'created_by' => 2, 'updated_by' => 2, 'action_by' => 2, 'created_at' => now(), 'updated_at' => now()]);
  $itemId = DB::table('stock_transfer_order_items')->insertGetId(['stock_transfer_order_id' => $stoId, 'product_id' => $p->id, 'uom_id' => $p->uom_id, 'quantity' => 5, 'created_at' => now(), 'updated_at' => now()]);
  $S = App\Http\Controllers\Branch\StockTransferOrderController::class; $D = App\Http\Controllers\Branch\StockTransferDeliveryController::class;
  $h6a = $st(2, $p->id); $h2a = $st(3, $p->id); $h2c = DB::table('branch_product')->where(['branch_id'=>3,'product_id'=>$p->id])->value('cost');
  echo "1 approve from H2 screen: " . $call($S, $h2, $stoId, ['status' => 'approved', 'item_id' => [$itemId], 'quantity' => [5]]) . "\n";
  echo "2 approve while still pending: " . $call($S, $h6, $stoId, ['status' => 'approved', 'item_id' => [$itemId], 'quantity' => [5]]) . "\n";
  echo "3 negative qty: " . $call($S, $h6, $stoId, ['status' => 'for_review', 'item_id' => [$itemId], 'quantity' => [-2]]) . "\n";
  echo "4 submit for review: " . $call($S, $h6, $stoId, ['status' => 'for_review', 'item_id' => [$itemId], 'quantity' => [5]]) . "\n";
  echo "5 approve (send 5): " . $call($S, $h6, $stoId, ['status' => 'approved', 'item_id' => [$itemId], 'quantity' => [5]]) . " | H6 stock " . $h6a . " -> " . $st(2, $p->id) . "\n";
  echo "6 approve again: " . $call($S, $h6, $stoId, ['status' => 'approved', 'item_id' => [$itemId], 'quantity' => [5]]) . " | deliveries created: " . DB::table('stock_transfer_deliveries')->where('stock_transfer_order_id', $stoId)->count() . "\n";
  $std = DB::table('stock_transfer_deliveries')->where('stock_transfer_order_id', $stoId)->first(); $sdi = DB::table('stock_transfer_delivery_items')->where('stock_transfer_delivery_id', $std->id)->value('id');
  echo "  delivery number: $std->std_number\n";
  echo "7 receive on H6 screen: " . $call($D, $h6, $std->id, ['status' => 'for_review', 'item_id' => [$sdi], 'qty' => [5]]) . "\n";
  echo "8 submit for review on H2: " . $call($D, $h2, $std->id, ['status' => 'for_review', 'item_id' => [$sdi], 'qty' => [5]]) . "\n";
  echo "9 receive 6 (more than sent): " . $call($D, $h2, $std->id, ['status' => 'approved', 'item_id' => [$sdi], 'qty' => [6]]) . "\n";
  echo "10 receive 4 (1 short): " . $call($D, $h2, $std->id, ['status' => 'approved', 'item_id' => [$sdi], 'qty' => [4]]) . " | H2 stock " . $h2a . " -> " . $st(3, $p->id) . "\n";
  echo "   cost: H6 " . DB::table('branch_product')->where(['branch_id'=>2,'product_id'=>$p->id])->value('cost') . ", H2 before $h2c -> " . DB::table('branch_product')->where(['branch_id'=>3,'product_id'=>$p->id])->value('cost') . "\n";
  echo "11 receive again: " . $call($D, $h2, $std->id, ['status' => 'approved', 'item_id' => [$sdi], 'qty' => [4]]) . " | H2 stock " . $st(3, $p->id) . "\n";
} finally { DB::rollBack(); DB::statement('SET FOREIGN_KEY_CHECKS=1'); echo "rolled back: H6 " . $st(2, $p->id) . ", H2 " . $st(3, $p->id) . "\n"; }
