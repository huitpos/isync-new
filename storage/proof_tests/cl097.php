<?php
// CL-097 base-cost load - rolled back.
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($path, $body) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
$ps = DB::table('products as p')->join('branch_product as b', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('b.branch_id', 3))
    ->where('p.company_id', 1)->where('p.status', 'active')->where('p.cost', '>', 50)->where('b.price', '>', 0)->limit(3)->get(['p.id', 'p.code', 'p.cost', 'p.price_basis_cost']);
$prices = fn () => DB::table('branch_product')->whereIn('product_id', $ps->pluck('id'))->orderBy('id')->pluck('price')->implode(',');
$p0 = $prices();
$lines = [['product_code' => (int) $ps[0]->code, 'base_cost' => round($ps[0]->cost * 1.2, 2)], ['product_code' => (int) $ps[1]->code, 'base_cost' => round($ps[1]->cost * 0.9, 2)], ['product_code' => (int) $ps[2]->code, 'base_cost' => (float) ($ps[2]->price_basis_cost > 0 ? $ps[2]->price_basis_cost : $ps[2]->cost)]];
[$s, $j] = $call('/base-costs', ['erp_reference' => 'T97-1', 'approved_by' => 'Encoder', 'dry_run' => true, 'lines' => $lines]);
echo "DRY $s ", $j['message'], " pct=", json_encode(array_column($j['data'], 'change_pct')), " base unchanged=", (float) App\Models\Product::find($ps[0]->id)->price_basis_cost == (float) $ps[0]->price_basis_cost ? 'yes' : 'NO', "\n";
[$s, $j] = $call('/base-costs', ['erp_reference' => 'T97-1', 'approved_by' => 'Encoder', 'lines' => $lines]);
echo "LOAD $s ", $j['message'], " base now ", App\Models\Product::find($ps[0]->id)->price_basis_cost, " prices unchanged=", $prices() === $p0 ? 'yes' : 'NO', "\n";
[$s, $j] = $call('/base-costs', ['erp_reference' => 'T97-1', 'approved_by' => 'Encoder', 'lines' => $lines]); echo "RESEND $s ", $j['message'], "\n";
[$s, $j] = $call('/base-costs', ['erp_reference' => 'T97-2', 'approved_by' => 'Encoder', 'lines' => [['product_code' => 99999999, 'base_cost' => 5]]]); echo "UNKNOWN $s ", $j['message'], "\n";
[$s, $j] = $call('/receivings', ['erp_reference' => 'T97-R', 'branch_id' => 3, 'approved_by' => 'Checker', 'lines' => [['product_code' => (int) $ps[0]->code, 'qty' => 1, 'unit_cost' => round($ps[0]->cost * 1.2, 2)]]]);
echo "DR_AT_NEW_BASE $s raised=", json_encode($j['data']['lines'][0]['prices_raised'] ?? null), "\n";
DB::rollBack(); echo "rolled back; loads now ", DB::table('erp_base_cost_loads')->count(), "\n";
