<?php
// CL-110b: set line reply shows each piece's share and flags review_price - rolled back.
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($m, $path, $body = []) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, $m, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T110B-R1', 'branch_id' => 4, 'approved_by' => 'C', 'lines' => [['product_code' => 90259, 'qty' => 1, 'unit_cost' => 2590]]]);
echo "SET LINE $s ", json_encode($j['data']['lines'][0]['set_pieces'] ?? $j), "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T110B-R2', 'branch_id' => 4, 'approved_by' => 'C', 'lines' => [['product_code' => 91312, 'qty' => 1, 'unit_cost' => 150]]]);
echo "PLAIN LINE $s set_pieces=", json_encode($j['data']['lines'][0]['set_pieces'] ?? 'missing'), "\n";
DB::rollBack(); echo "rolled back\n";
