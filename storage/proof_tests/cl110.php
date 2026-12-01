<?php
// CL-110 sets: main piece takes the remainder of the set cost, pieces' prices untouched, price rule on the set - rolled back.
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($m, $path, $body = []) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, $m, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
$base = ['approved_by' => 'A', 'department_id' => 1, 'category_id' => 1, 'subcategory_id' => 1, 'uom_id' => 1, 'item_type_id' => 1];
[, $m] = $call('POST', '/products', $base + ['erp_item_id' => 'T110-M', 'name' => 'Zz Proof Bowl Main', 'cost' => 100, 'srp' => 160]);
[, $x] = $call('POST', '/products', $base + ['erp_item_id' => 'T110-X', 'name' => 'Zz Proof Holder Acc', 'cost' => 20, 'srp' => 40]);
[$s, $j] = $call('POST', '/products', $base + ['erp_item_id' => 'T110-S0', 'name' => 'Zz Proof Set No Main', 'cost' => 150, 'srp' => 250,
    'pieces' => [['product_code' => $m['data']['product_code'], 'qty' => 1], ['product_code' => $x['data']['product_code'], 'qty' => 2]]]);
echo "1 NEW SET WITHOUT MAIN: $s ", json_encode($j['problems'] ?? $j['message']), "\n";
[$s, $j] = $call('POST', '/products', $base + ['erp_item_id' => 'T110-S1', 'name' => 'Zz Proof Set Low', 'cost' => 40, 'srp' => 250,
    'pieces' => [['product_code' => $m['data']['product_code'], 'qty' => 1, 'main' => true], ['product_code' => $x['data']['product_code'], 'qty' => 2]]]);
echo "2 NEW SET COST TOO LOW: $s ", json_encode($j['problems'] ?? $j['message']), "\n";
[$s, $set] = $call('POST', '/products', $base + ['erp_item_id' => 'T110-S', 'name' => 'Zz Proof Set Good', 'cost' => 150, 'srp' => 250,
    'pieces' => [['product_code' => $m['data']['product_code'], 'qty' => 1, 'main' => true], ['product_code' => $x['data']['product_code'], 'qty' => 2]]]);
echo "3 NEW SET OK: $s pieces=", json_encode($set['data']['set_pieces'] ?? $set), "\n";
$row = fn ($code, $b) => DB::table('branch_product')->join('products', 'products.id', '=', 'branch_product.product_id')->where('products.code', $code)->where('branch_id', $b)
    ->first(['branch_product.stock', 'branch_product.cost', 'branch_product.price', 'products.srp', 'products.cost as pcost', 'products.price_basis_cost']);
$sc = $set['data']['product_code']; $mc = $m['data']['product_code']; $xc = $x['data']['product_code'];
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T110-R0', 'branch_id' => 4, 'approved_by' => 'C', 'lines' => [['product_code' => $sc, 'qty' => 1, 'unit_cost' => 35]]]);
echo "4 RECEIVE SET AT 35 (accessories 40): $s ", json_encode($j['problems'] ?? $j['message']), "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T110-R1', 'branch_id' => 4, 'approved_by' => 'C', 'lines' => [['product_code' => $sc, 'qty' => 3, 'unit_cost' => 180]]]);
echo "5 RECEIVE 3 SETS AT 180: $s ", $j['message'] ?? json_encode($j), "\n";
$rm = $row($mc, 4); $rx = $row($xc, 4); $rs = $row($sc, 4);
echo "   main: stock {$rm->stock} (3) cost {$rm->cost} (140) srp {$rm->srp} (160 unchanged) price {$rm->price} (160)\n";
echo "   acc : stock {$rx->stock} (6) cost {$rx->cost} (20) srp {$rx->srp} (40 unchanged)\n";
echo "   set : stock {$rs->stock} (0) srp {$rs->srp} (300 = 250*180/150) price {$rs->price} (300) base {$rs->price_basis_cost} (180) cost {$rs->pcost} (180)\n";
echo "   other branch set price ", $row($sc, 2)->price, " (300)\n";
[$s, $j] = $call('GET', '/products?changed_since=' . now()->subMinute()->toDateTimeString());
echo "6 FEED ", json_encode(collect($j['data'])->firstWhere('erp_item_id', 'T110-S')['set_pieces'] ?? null), "\n";
// fallback: no main marked -> highest value piece
DB::table('bundle_product')->where('product_id', $set['data']['product_id'])->update(['is_main' => 0]);
$sp = App\Services\DeliveryPosting::setCostSplit(App\Models\Product::find($set['data']['product_id']), 150);
echo "7 NO MAIN MARKED -> main is ", $sp['main'] == $m['data']['product_id'] ? 'the bowl (highest value) OK' : 'WRONG', " costs ", json_encode(array_values($sp['costs'])), "\n";
// POS receiving approval check
$e = App\Services\DeliveryPosting::setProblem(App\Models\Product::find($set['data']['product_id']), 30, 1);
echo "8 POS CHECK AT 30: ", $e ?: 'none', "\n";
// cashier feed: hidden piece goes to the cashier (as a set piece)
$hid = DB::table('item_types')->insertGetId(['company_id' => 1, 'status' => 'active', 'name' => 'Zz hidden', 'show_in_cashier' => 0, 'created_at' => now(), 'updated_at' => now()]);
DB::table('products')->where('id', $x['data']['product_id'])->update(['item_type_id' => $hid]);
$r = app(App\Http\Controllers\Api\MiscController::class)->products(Illuminate\Http\Request::create('/', 'GET', ['from_date' => now()->subMinute()->toDateTimeString()]), 4);
$feed = collect(json_decode($r->getContent(), true)['data']);
$ids = $feed->pluck('id');
echo "9 CASHIER FEED has hidden piece: ", $ids->contains($x['data']['product_id']) ? 'yes' : 'NO', ", show_in_cashier sent: ",
    json_encode($feed->firstWhere('id', $x['data']['product_id'])['item_type']['show_in_cashier'] ?? null), "\n";
DB::rollBack(); echo "rolled back\n";
