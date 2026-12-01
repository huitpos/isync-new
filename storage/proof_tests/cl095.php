<?php
// CL-095 free goods: stock at average cost, prices on paid cost; next DR at the paid cost raises nothing. Rolled back.
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($path, $body) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
$x = DB::table('products as p')->join('branch_product as b', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('b.branch_id', 3))
    ->where('p.company_id', 1)->where('p.cost', '>', 50)->where('b.price', '>', 0)->whereColumn('b.price', '>', 'p.cost')->first(['p.id', 'p.code']);
$P = fn () => App\Models\Product::find($x->id);
$base = ($b = (float) $P()->price_basis_cost) > 0 ? $b : (float) $P()->cost;
$price = fn () => (float) DB::table('branch_product')->where('product_id', $x->id)->where('branch_id', 3)->value('price');
$p0 = $price(); $paid = round($base * 1.10, 2); $avg = round($paid * 100 / 101, 4);
[$s, $j] = $call('/receivings', ['erp_reference' => 'T95-1', 'branch_id' => 3, 'approved_by' => 'Checker', 'lines' => [['product_code' => (int) $x->code, 'qty' => 101, 'unit_cost' => $avg, 'basis_cost' => $paid]]]);
echo "1 FREE_GOODS $s price $p0->", $price(), " (expect ", ceil(round($p0 * $paid / $base, 4)), ") base now ", $P()->price_basis_cost, " (expect $paid) latest cost ", $P()->cost, " (avg $avg) line basis_cost=", $j['data']['lines'][0]['basis_cost'] ?? 'missing', "\n";
$p1 = $price();
[$s, $j] = $call('/receivings', ['erp_reference' => 'T95-2', 'branch_id' => 3, 'approved_by' => 'Checker', 'lines' => [['product_code' => (int) $x->code, 'qty' => 10, 'unit_cost' => $paid]]]);
echo "2 NEXT_DR_AT_PAID $s raised=", json_encode($j['data']['lines'][0]['prices_raised']), " price same=", $price() == $p1 ? 'yes' : 'NO', "\n";
[$s, $j] = $call('/receivings', ['erp_reference' => 'T95-3', 'branch_id' => 3, 'approved_by' => 'Checker', 'lines' => [['product_code' => (int) $x->code, 'qty' => 1, 'unit_cost' => $avg, 'basis_cost' => $paid, 'prices' => [['branch_id' => 3, 'price' => floor($avg) + 0.5]]]]]);
echo "3 BELOW_PAID_COST $s ", $j['message'] ?? '', "\n";
DB::rollBack(); echo "rolled back\n";
