<?php
// CL-108 POS count screen with the count-time rule - rolled back (OFFICE TEST branch 4).
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$api = function ($path, $body) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    return app()->handle($r)->getStatusCode();
};
$A = DB::table('products as p')->join('branch_product as b', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('b.branch_id', 4))->leftJoin('bundle_product as x', 'x.product_id', '=', 'p.id')->whereNull('x.id')
    ->where('p.company_id', 1)->where('p.status', 'active')->where('p.cost', '>', 20)->whereNotIn('p.code', [85246, 85247, 85250])->first(['p.id', 'p.code', 'p.uom_id', 'p.department_id']);
$st = fn () => (float) DB::table('branch_product')->where('branch_id', 4)->where('product_id', $A->id)->value('stock');
$s0 = $st();
$api('/receivings', ['erp_reference' => 'T108-R1', 'branch_id' => 4, 'approved_by' => 'C', 'lines' => [['product_code' => (int) $A->code, 'qty' => 10, 'unit_cost' => 30]]]);
sleep(1); $T = now()->format('Y-m-d H:i:s'); sleep(1);
$api('/receivings', ['erp_reference' => 'T108-R2', 'branch_id' => 4, 'approved_by' => 'C', 'lines' => [['product_code' => (int) $A->code, 'qty' => 3, 'unit_cost' => 30]]]);
Illuminate\Support\Facades\Auth::forgetGuards(); auth()->login(App\Models\User::find(2));
$sess = app('session.store'); $sess->start(); $sess->put('_token', 'x');
$go = function ($m, $url, $data) use ($sess) { $r = Illuminate\Http\Request::create($url, $m, $data + ['_token' => 'x']); $r->setLaravelSession($sess); $res = app()->handle($r); $e = $sess->get('error'); $sess->forget('error'); return [$res->getStatusCode(), $e]; };
$b = ['companySlug' => 'huit-proof', 'branchSlug' => 'office-test-proof'];
echo "STOCK before count ", $st(), " (start $s0, +10 before count time, +3 after)\n";
[$s, $e] = $go('POST', route('branch.product-physical-counts.store', $b), ['department_id' => $A->department_id, 'counted_at' => $T, 'pr_items' => [['product_id' => $A->id, 'quantity' => 8, 'uom_id' => $A->uom_id]]]);
$c = DB::table('product_physical_counts')->where('branch_id', 4)->orderByDesc('id')->first();
echo "SUBMIT $s ", $e ?? '-', " status=", $c->status, " counted_at=", $c->counted_at, "\n";
[$s, $e] = $go('PUT', route('branch.product-physical-counts.update', $b + ['product_physical_count' => $c->id]), ['status' => 'approved']);
echo "APPROVE $s ", $e ?? '-', " -> stock ", $st(), " (expect 8 counted + 3 after = 11)\n";
[$s, $e] = $go('POST', route('branch.product-physical-counts.store', $b), ['department_id' => $A->department_id, 'pr_items' => [['product_id' => $A->id, 'quantity' => 8, 'uom_id' => $A->uom_id]]]);
echo "SUBMIT WITHOUT COUNT TIME $s ", ($sess->get('errors') ? 'refused (counted_at required)' : 'accepted?'), "\n";
DB::rollBack(); echo "rolled back; stock ", $st(), "\n";
