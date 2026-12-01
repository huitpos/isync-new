<?php
// CL-104 inactive items - rolled back.
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($path, $body) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
$p = DB::table('products')->where('company_id', 1)->where('status', 'inactive')->first(['id', 'code']);
$rcv = ['erp_reference' => 'T104-R', 'branch_id' => 3, 'approved_by' => 'C', 'lines' => [['product_code' => (int) $p->code, 'qty' => 1, 'unit_cost' => 10]]];
[$s, $j] = $call('/receivings', $rcv); echo "1 RECEIVE_INACTIVE $s ", $j['message'] ?? '', " ", json_encode($j['inactive_product_codes'] ?? []), "\n";
[$s, $j] = $call("/products/{$p->code}/activate", ['reason' => 'x']); echo "2 ACTIVATE_NO_APPROVER $s ", json_encode(array_keys($j['errors'] ?? [])), "\n";
[$s, $j] = $call("/products/{$p->code}/activate", ['approved_by' => 'Approver', 'reason' => 'PO 123 approved']); echo "3 ACTIVATE $s ", $j['message'], " status=", $j['data']['status'], "\n";
[$s, $j] = $call("/products/{$p->code}/activate", ['approved_by' => 'Approver', 'reason' => 'again']); echo "4 AGAIN $s ", $j['message'], "\n";
[$s, $j] = $call('/receivings', $rcv); echo "5 RECEIVE_NOW $s ", $j['message'] ?? json_encode($j), "\n";
[$s, $j] = $call("/products/99999999/activate", ['approved_by' => 'A', 'reason' => 'x']); echo "6 UNKNOWN $s\n";
DB::rollBack(); echo "rolled back; item status ", DB::table('products')->where('id', $p->id)->value('status'), "\n";
