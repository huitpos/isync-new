<?php
// CL-100 receiving that would leave a branch below the new cost - rolled back.
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($path, $body) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
[$s, $j] = $call('/products', ['erp_item_id' => 'T100-ITEM', 'approved_by' => 'A', 'name' => 'Zz Proof Test Cl100 Item', 'department_id' => 1, 'category_id' => 1, 'subcategory_id' => 1, 'uom_id' => 1, 'item_type_id' => 1, 'cost' => 0, 'srp' => 150]);
$code = $j['data']['product_code']; $id = $j['data']['product_id']; echo "ITEM $s code=$code cost 0 srp 150\n";
$stock = fn () => (float) DB::table('branch_product')->where('product_id', $id)->where('branch_id', 2)->value('stock');
$line = ['product_code' => $code, 'qty' => 5, 'unit_cost' => 200];
[$s, $j] = $call('/receivings', ['erp_reference' => 'T100-1', 'branch_id' => 2, 'approved_by' => 'C', 'lines' => [$line]]);
echo "1 COST_ABOVE_PRICE $s ", $j['message'] ?? '', " ", json_encode($j['problems'] ?? []), " stock=", $stock(), "\n";
[$s, $j] = $call('/receivings', ['erp_reference' => 'T100-2', 'branch_id' => 2, 'approved_by' => 'C', 'price_approved_by' => 'E', 'lines' => [$line + ['prices' => [['branch_id' => 2, 'price' => 260]]]]]);
echo "2 ONLY_H6_AGREED $s ", $j['message'] ?? '', " ", json_encode($j['problems'] ?? []), "\n";
[$s, $j] = $call('/receivings', ['erp_reference' => 'T100-3', 'branch_id' => 2, 'approved_by' => 'C', 'price_approved_by' => 'E', 'lines' => [$line + ['prices' => [['branch_id' => 2, 'price' => 260], ['branch_id' => 3, 'price' => 255], ['branch_id' => 4, 'price' => 260]]]]]);
echo "3 BOTH_AGREED $s ", $j['message'] ?? '', " prices=", DB::table('branch_product')->where('product_id', $id)->orderBy('branch_id')->pluck('price')->implode('/'), " stock=", $stock(), "\n";
[$s, $j] = $call('/products', ['erp_item_id' => 'T100-ITEM2', 'approved_by' => 'A', 'name' => 'Zz Proof Test Cl100 Item Two', 'department_id' => 1, 'category_id' => 1, 'subcategory_id' => 1, 'uom_id' => 1, 'item_type_id' => 1, 'cost' => 0, 'srp' => 150]);
[$s, $j] = $call('/receivings', ['erp_reference' => 'T100-4', 'branch_id' => 2, 'approved_by' => 'C', 'lines' => [['product_code' => $j['data']['product_code'], 'qty' => 1, 'unit_cost' => 200, 'below_cost_ok' => true]]]);
echo "4 LINE_BELOW_COST_OK $s ", $j['message'] ?? '', "\n";
DB::rollBack(); echo "rolled back\n";
