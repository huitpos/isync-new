<?php
// CL-105 sets without stock of their own - rolled back.
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($m, $path, $body = []) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, $m, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
$base = ['approved_by' => 'A', 'department_id' => 1, 'category_id' => 1, 'subcategory_id' => 1, 'uom_id' => 1, 'item_type_id' => 1];
[, $a] = $call('POST', '/products', $base + ['erp_item_id' => 'T105-P1', 'name' => 'Zz Proof Hinge 4in', 'cost' => 10, 'srp' => 15]);
[, $b] = $call('POST', '/products', $base + ['erp_item_id' => 'T105-P2', 'name' => 'Zz Proof Screw 1in', 'cost' => 2, 'srp' => 3]);
[$s, $set] = $call('POST', '/products', $base + ['erp_item_id' => 'T105-S', 'name' => 'Zz Proof Hinge Set', 'cost' => 18, 'srp' => 30,
    'pieces' => [['product_code' => $a['data']['product_code'], 'qty' => 1], ['product_code' => $b['data']['product_code'], 'qty' => 4]]]);
echo "SET CREATED $s pieces=", json_encode($set['data']['set_pieces'] ?? $set), "\n";
$st = fn ($code) => (float) DB::table('branch_product')->join('products', 'products.id', '=', 'branch_product.product_id')->where('products.code', $code)->where('branch_id', 3)->value('stock');
$bc = fn ($code) => (float) DB::table('branch_product')->join('products', 'products.id', '=', 'branch_product.product_id')->where('products.code', $code)->where('branch_id', 3)->value('branch_product.cost');
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T105-R1', 'branch_id' => 3, 'approved_by' => 'C', 'lines' => [['product_code' => $set['data']['product_code'], 'qty' => 5, 'unit_cost' => 18]]]);
echo "RECEIVE 5 SETS $s ", $j['message'] ?? json_encode($j), " | set stock ", $st($set['data']['product_code']), " hinge ", $st($a['data']['product_code']), " (expect 5) screws ", $st($b['data']['product_code']), " (expect 20) | hinge cost ", $bc($a['data']['product_code']), " screw cost ", $bc($b['data']['product_code']), "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T105-R2', 'branch_id' => 3, 'approved_by' => 'C', 'lines' => [['product_code' => $set['data']['product_code'], 'qty' => 1, 'unit_cost' => 18], ['product_code' => $b['data']['product_code'], 'qty' => 10, 'unit_cost' => 2]]]);
echo "SET + PIECE SAME RECEIVING $s ", $j['message'] ?? '', "\n";
$comp = app(App\Services\SaleStock::class)->components(App\Models\Product::find($set['data']['product_id']), 2);
echo "SALE OF 2 SETS MOVES: ", json_encode(array_map(fn ($c) => [(int) $c[0]->code, $c[1]], $comp)), " (set itself not moved)\n";
[$s, $j] = $call('GET', '/products?changed_since=' . now()->subMinute()->toDateTimeString());
echo "FEED set_pieces=", json_encode(collect($j['data'])->firstWhere('erp_item_id', 'T105-S')['set_pieces'] ?? null), "\n";
$sole = app(App\Services\SaleStock::class)->components(App\Models\Product::find($a['data']['product_id']), 3);
echo "SINGLE PIECE SALE: ", json_encode(array_map(fn ($c) => [(int) $c[0]->code, $c[1]], $sole)), "\n";
DB::rollBack(); echo "rolled back\n";
