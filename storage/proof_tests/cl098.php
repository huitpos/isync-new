<?php
// CL-098 free item with no paid line - rolled back.
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($body) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1/receivings', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
$x = DB::table('products as p')->join('branch_product as b', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('b.branch_id', 2))
    ->where('p.company_id', 1)->where('p.status', 'active')->where('p.cost', '>', 50)->where('b.price', '>', 0)->where('b.stock', '>', 0)->first(['p.id', 'p.code']);
$bp = fn () => DB::table('branch_product')->where('product_id', $x->id)->where('branch_id', 2)->first(['stock', 'cost', 'price']);
$P = fn () => App\Models\Product::find($x->id);
$b0 = $bp(); $c0 = (float) $P()->cost; $base0 = (float) $P()->price_basis_cost;
foreach ([['T98-A', null], ['T98-B', $base0 ?: null]] as [$ref, $basis]) {
    $line = ['product_code' => (int) $x->code, 'qty' => 1, 'unit_cost' => 0]; if ($basis) $line['basis_cost'] = $basis;
    [$s, $j] = $call(['erp_reference' => $ref, 'branch_id' => 2, 'approved_by' => 'Checker', 'lines' => [$line]]);
    $b = $bp();
    echo "$ref (basis ", $basis ? 'current base' : 'none', ") $s ", $j['message'] ?? json_encode($j), " stock {$b0->stock}->{$b->stock} branch cost {$b0->cost}->{$b->cost} price {$b0->price}->{$b->price} latest cost $c0->", $P()->cost, " base $base0->", $P()->price_basis_cost, "\n";
}
DB::rollBack(); echo "rolled back\n";
