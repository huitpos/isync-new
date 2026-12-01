<?php
// ERP receiving test - everything rolled back at the end (proof stock/prices untouched)
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$tok = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write']); $plain = $tok->plainTextToken;
$call = function ($method, $path, $body = []) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, $method, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
$bp = fn ($pid) => DB::table('branch_product')->where('branch_id', 3)->where('product_id', $pid)->first(['stock', 'cost', 'price']);
$pick = DB::table('branch_product as b')->join('products as p', 'p.id', '=', 'b.product_id')->where('b.branch_id', 3)->where('p.cost', '>', 10)->where('b.price', '>', 0)->limit(2)->get(['p.id', 'p.name', 'p.cost', 'p.price_basis_cost', 'p.uom_id']);
[$a, $b] = [$pick[0], $pick[1]];
$basisA = $a->price_basis_cost > 0 ? $a->price_basis_cost : $a->cost; $basisB = $b->price_basis_cost > 0 ? $b->price_basis_cost : $b->cost;
echo "A {$a->name} basis $basisA before ", json_encode($bp($a->id)), "\nB {$b->name} basis $basisB before ", json_encode($bp($b->id)), "\n";
$body = ['erp_reference' => 'TEST-RR-001', 'branch_id' => 3, 'supplier_name' => 'Test Supplier', 'supplier_invoice' => 'SI-123', 'approved_by' => 'Test Checker',
    'lines' => [['product_id' => $a->id, 'qty' => 10, 'unit_cost' => round($basisA * 1.10, 2)], ['product_id' => $b->id, 'qty' => 5, 'unit_cost' => round($basisB * 0.90, 2)]]];
[$s, $j] = $call('POST', '/receivings', $body);
echo "POST $s ", $j['message'] ?? '', " rr=", $j['data']['rr_number'] ?? '', " lines=", json_encode(array_map(fn ($l) => [$l['result'], $l['old_branch_cost'], $l['new_branch_cost'], $l['prices_raised']], $j['data']['lines'] ?? [])), "\n";
echo "A after ", json_encode($bp($a->id)), "  (stock +10, price up ~10%)\nB after ", json_encode($bp($b->id)), "  (stock +5, price same)\n";
[$s, $j] = $call('POST', '/receivings', $body); echo "RESEND $s ", $j['message'] ?? '', " A stock now ", $bp($a->id)->stock, "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'TEST-RR-002', 'branch_id' => 3, 'approved_by' => 'x', 'lines' => [['product_id' => $a->id, 'qty' => 1, 'unit_cost' => 1], ['product_id' => $a->id, 'qty' => 1, 'unit_cost' => 1]]]); echo "DUP $s ", $j['message'], "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'TEST-RR-003', 'branch_id' => 3, 'approved_by' => 'x', 'lines' => [['product_id' => 99999999, 'qty' => 1, 'unit_cost' => 1]]]); echo "UNKNOWN $s ", $j['message'], "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'TEST-RR-004', 'branch_id' => 999, 'approved_by' => 'x', 'lines' => [['product_id' => $a->id, 'qty' => 1, 'unit_cost' => 1]]]); echo "BRANCH $s ", $j['message'], "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'TEST-RR-005', 'branch_id' => 3, 'lines' => []]); echo "INVALID $s ", json_encode(array_keys($j['errors'] ?? [])), "\n";
[$s, $j] = $call('GET', '/receivings?erp_reference=TEST-RR-001'); echo "GET $s count=", $j['count'], "\n";
$ro = App\Models\User::find($user->id)->createToken('huit', ['huit:read'])->plainTextToken;
$r = Illuminate\Http\Request::create('/api/erp/v1/receivings', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $ro, 'HTTP_ACCEPT' => 'application/json'], json_encode($body)); echo "READ-ONLY KEY ", app()->handle($r)->getStatusCode(), "\n";
echo "stock log: ", json_encode(DB::table('product_count_logs')->where('object_type', 'erp_receivings')->get(['product_id', 'old_quantity', 'new_quantity'])), "\n";
auth()->login(App\Models\User::find(2)); $u = route('company.reports.erp-receivings', ['companySlug' => 'huit-proof']) . '?branch_id=3';
$h = app()->handle(Illuminate\Http\Request::create($u, 'GET')); echo "PAGE ", $h->getStatusCode(), " ", str_contains($h->getContent(), 'TEST-RR-001') ? 'shows receiving' : 'missing', "\n";
DB::rollBack(); echo "rolled back; erp_receivings rows now ", DB::table('erp_receivings')->count(), "\n";
