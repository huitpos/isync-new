<?php
// CL-099 ERP new item - rolled back.
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($m, $path, $body = []) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, $m, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
[$s, $j] = $call('GET', '/catalog'); echo "CATALOG $s ", json_encode(array_map('count', $j['data'])), "\n";
$maxCode = DB::table('products')->where('company_id', 1)->max('code');
$item = ['erp_item_id' => 'ERP-ITEM-TEST-1', 'approved_by' => 'Approver', 'name' => 'Zz Proof Test Hammer 16oz', 'department_id' => 1, 'category_id' => 1, 'subcategory_id' => 1,
    'uom_id' => 1, 'item_type_id' => 1, 'cost' => 200, 'srp' => 260, 'branch_prices' => [['branch_id' => 3, 'price' => 255]]];
[$s, $j] = $call('POST', '/products', $item);
echo "CREATE $s ", $j['message'] ?? json_encode($j), " code=", $j['data']['product_code'] ?? '-', " (expect ", $maxCode + 1, ") branches=", json_encode($j['data']['branches'] ?? []), " abbr=", $j['data']['abbreviation'] ?? '', "\n";
$p = App\Models\Product::where('erp_item_id', 'ERP-ITEM-TEST-1')->first();
echo "SAME AS BACK OFFICE: code assigned=", $p->code, " status=", $p->status, " base=", $p->price_basis_cost, " item_type=", $p->item_type_id, " delivery_uom=", $p->delivery_uom_id, "\n";
[$s, $j] = $call('POST', '/products', $item); echo "RESEND $s ", $j['message'], "\n";
[$s, $j] = $call('POST', '/products', array_merge($item, ['erp_item_id' => 'ERP-ITEM-TEST-2', 'name' => 'ZZ  proof test hammer 16 oz.'])); echo "NEAR_COPY $s ", json_encode($j['problems'] ?? $j), "\n";
[$s, $j] = $call('POST', '/products', array_merge($item, ['erp_item_id' => 'ERP-ITEM-TEST-3', 'name' => 'Zz Proof Test Saw', 'srp' => 150])); echo "BELOW_COST $s ", json_encode($j['problems'] ?? $j), "\n";
[$s, $j] = $call('POST', '/products', array_merge($item, ['erp_item_id' => 'ERP-ITEM-TEST-4', 'name' => 'Zz Proof Test Saw', 'department_id' => 999999])); echo "BAD_DEPT $s ", json_encode(array_keys($j['errors'] ?? [])), "\n";
[$s, $j] = $call('GET', '/products?changed_since=' . now()->subMinute()->toDateTimeString()); echo "IN_FEED $s ", collect($j['data'])->contains(fn ($x) => $x['erp_item_id'] === 'ERP-ITEM-TEST-1') ? 'yes' : 'no', "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T99-R1', 'branch_id' => 3, 'approved_by' => 'Checker', 'lines' => [['product_code' => (int) $p->code, 'qty' => 10, 'unit_cost' => 200]]]);
echo "RECEIVE $s ", $j['message'] ?? '', " stock=", DB::table('branch_product')->where('product_id', $p->id)->where('branch_id', 3)->value('stock'), "\n";
$cashier = DB::table('branch_product')->join('products', 'products.id', '=', 'branch_product.product_id')->join('item_types', 'item_types.id', '=', 'products.item_type_id')
    ->where('branch_product.branch_id', 3)->where('products.id', $p->id)->where('item_types.show_in_cashier', true)->where('products.created_at', '>=', now()->subMinute())->exists();
echo "CASHIER_SYNC_PICKS_UP ", $cashier ? 'yes' : 'no', "\n";

DB::rollBack(); echo "rolled back; erp items now ", DB::table('products')->whereNotNull('erp_item_id')->count(), "\n";
