<?php
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($m, $path, $body = []) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, $m, $m === 'GET' ? $body : [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], $m === 'GET' ? null : json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
$p = DB::table('products')->where('company_id', 1)->where('status', 'inactive')->first(['id', 'code']);
DB::table('branch_product')->where('product_id', $p->id)->where('branch_id', 2)->update(['stock' => 12]);
[$s, $j] = $call('GET', '/stock', ['branch_id' => 2, 'status' => 'inactive', 'in_stock' => 1]);
echo "1 INACTIVE WITH STOCK at H6: $s count ", $j['count'], " includes test item: ", collect($j['data'])->contains('product_code', (int) $p->code) ? 'yes' : 'NO', "\n";
[$s, $j] = $call('POST', "/products/{$p->code}/activate", ['approved_by' => 'J. Tester', 'reason' => 'TEST reactivation for delivery']);
echo "2 ACTIVATE: $s ", json_encode($j['activation'] ?? $j), "\n";
[$s, $j] = $call('POST', "/products/{$p->code}/activate", ['approved_by' => 'J. Tester', 'reason' => 'TEST again']);
echo "3 AGAIN: $s ", json_encode($j['activation'] ?? $j), "\n";
DB::rollBack();
