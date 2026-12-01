<?php
// CL-094 test - rolled back at the end. Codes and numbers only.
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($method, $path, $body = []) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, $method, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
$pick = DB::table('products as p')->join('branch_product as a', fn ($j) => $j->on('a.product_id', '=', 'p.id')->where('a.branch_id', 2))
    ->join('branch_product as b', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('b.branch_id', 3))
    ->where('p.company_id', 1)->where('p.cost', '>', 50)->where('a.price', '>', 0)->where('b.price', '>', 0)->whereColumn('a.price', '>', 'p.cost')
    ->limit(4)->get(['p.id', 'p.code']);
$P = fn ($id) => App\Models\Product::find($id);
$basis = fn ($id) => ($b = (float) $P($id)->price_basis_cost) > 0 ? $b : (float) $P($id)->cost;
$bp = fn ($id, $br) => (float) DB::table('branch_product')->where('product_id', $id)->where('branch_id', $br)->value('price');
$stock = fn ($id) => (float) DB::table('branch_product')->where('product_id', $id)->where('branch_id', 3)->value('stock');

// 1. receiving + agreed price for H2 only
$x = $pick[0]; $bx = $basis($x->id); $h6 = $bp($x->id, 2); $h2 = $bp($x->id, 3);
$cost = round($bx * 1.10, 2); $calcH2 = ceil(round($h2 * ($cost / $bx), 4)); $agreed = max($calcH2 - 3, ceil($cost) + 1);
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T94-R1', 'branch_id' => 3, 'approved_by' => 'Checker', 'price_approved_by' => 'Encoder',
    'lines' => [['product_code' => (int) $x->code, 'qty' => 5, 'unit_cost' => $cost, 'prices' => [['branch_id' => 3, 'price' => $agreed]]]]]);
$bpl = collect($j['data']['lines'][0]['branch_prices'] ?? [])->keyBy('branch_id');
echo "1 RECEIVING+AGREED $s H6 $h6->", $bp($x->id, 2), " (rule, expect ", ceil(round($h6 * ($cost / $bx), 4)), ") H2 $h2->", $bp($x->id, 3), " (agreed $agreed, calc $calcH2) reply=", json_encode($bpl->map(fn ($p) => [$p['result'], $p['difference_from_calculated']])), "\n";

// 2. below cost refused, nothing booked; then allowed with flag
$y = $pick[1]; $by = $basis($y->id); $st = $stock($y->id);
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T94-R2', 'branch_id' => 3, 'approved_by' => 'Checker',
    'lines' => [['product_code' => (int) $y->code, 'qty' => 2, 'unit_cost' => $by, 'prices' => [['branch_id' => 3, 'price' => floor($by * 0.8)]]]]]);
echo "2 BELOW_COST $s ", $j['message'] ?? '', " stock unchanged=", $stock($y->id) == $st ? 'yes' : 'NO', "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T94-R2', 'branch_id' => 3, 'approved_by' => 'Checker',
    'lines' => [['product_code' => (int) $y->code, 'qty' => 2, 'unit_cost' => $by, 'prices' => [['branch_id' => 3, 'price' => floor($by * 0.8), 'below_cost_ok' => true]]]]]);
echo "2 BELOW_COST_OK $s ", $j['message'] ?? '', " H2 now ", $bp($y->id, 3), " (", floor($by * 0.8), ")\n";

// 3. price-only with higher base cost: H2 agreed, H6 follows rule; then a DR at that cost raises nothing
$z = $pick[2]; $bz = $basis($z->id); $z6 = $bp($z->id, 2); $z2 = $bp($z->id, 3); $nb = round($bz * 1.05, 4);
[$s, $j] = $call('POST', '/prices', ['erp_reference' => 'T94-P1', 'approved_by' => 'Encoder', 'reason' => 'competition',
    'lines' => [['product_code' => (int) $z->code, 'branch_id' => 3, 'price' => ceil($z2 * 1.02), 'basis_cost' => $nb]]]);
echo "3 PRICE_ONLY $s ", $j['message'] ?? json_encode($j), " H2 $z2->", $bp($z->id, 3), " H6 $z6->", $bp($z->id, 2), " (expect ", ceil(round($z6 * 1.05, 4)), ") base ", $basis($z->id), " other_raised=", count($j['data']['other_branches_raised'] ?? []), "\n";
$before = [$bp($z->id, 2), $bp($z->id, 3)];
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T94-R3', 'branch_id' => 3, 'approved_by' => 'Checker', 'lines' => [['product_code' => (int) $z->code, 'qty' => 1, 'unit_cost' => $nb]]]);
echo "3 DR_AT_THAT_COST $s raised=", json_encode($j['data']['lines'][0]['prices_raised'] ?? null), " prices same=", [$bp($z->id, 2), $bp($z->id, 3)] == $before ? 'yes' : 'NO', "\n";
[$s, $j] = $call('POST', '/prices', ['erp_reference' => 'T94-P1', 'approved_by' => 'Encoder', 'lines' => [['product_code' => (int) $z->code, 'branch_id' => 3, 'price' => 1]]]);
echo "3 RESEND $s ", $j['message'], "\n";
[$s, $j] = $call('POST', '/prices', ['erp_reference' => 'T94-P2', 'approved_by' => 'Encoder', 'lines' => [['product_code' => (int) $z->code, 'branch_id' => 3, 'price' => 1], ['product_code' => 99999999, 'branch_id' => 3, 'price' => 5]]]);
echo "3 REFUSED $s ", $j['message'], " ", json_encode($j['problems'] ?? []), "\n";

// 4. scheduled increase; DR before the date waits; applied when due
$w = $pick[3]; $bw = $basis($w->id); $w6 = $bp($w->id, 2); $w2 = $bp($w->id, 3); $wb = round($bw * 1.08, 4);
[$s, $j] = $call('POST', '/prices', ['erp_reference' => 'T94-P3', 'approved_by' => 'Encoder', 'reason' => 'announced increase', 'effective_at' => now()->addHour()->toDateTimeString(),
    'lines' => [['product_code' => (int) $w->code, 'branch_id' => 3, 'price' => ceil($w2 * 1.08), 'basis_cost' => $wb]]]);
echo "4 SCHEDULED $s ", $j['message'], " status=", $j['data']['status'], " H2 unchanged=", $bp($w->id, 3) == $w2 ? 'yes' : 'NO', "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'T94-R4', 'branch_id' => 3, 'approved_by' => 'Checker', 'lines' => [['product_code' => (int) $w->code, 'qty' => 1, 'unit_cost' => $wb]]]);
echo "4 DR_BEFORE_DATE $s raised=", json_encode($j['data']['lines'][0]['prices_raised'] ?? null), " prices unchanged=", ($bp($w->id, 2) == $w6 && $bp($w->id, 3) == $w2) ? 'yes' : 'NO', "\n";
DB::table('erp_price_changes')->where('erp_reference', 'T94-P3')->update(['effective_at' => now()->subMinute()]);
echo "4 APPLY_DUE ", App\Services\ErpPricing::applyDue(), " H2 ", $bp($w->id, 3), " (", ceil($w2 * 1.08), ") H6 $w6->", $bp($w->id, 2), " (expect ", ceil(round($w6 * 1.08, 4)), ")\n";

// 5. product feed
[$s, $j] = $call('GET', '/products?changed_since=' . now()->subMinutes(5)->toDateTimeString());
$f = $j['data'][0] ?? []; echo "5 FEED $s count=", $j['count'], " base_cost=", isset($f['base_cost']) ? 'yes' : 'no', " branches=", json_encode(array_keys($f['branches'][0] ?? [])), "\n";
echo "LOG erp rows=", DB::table('price_change_logs')->where('source', 'erp')->count(), "\n";
DB::rollBack(); echo "rolled back; erp_price_changes rows now ", DB::table('erp_price_changes')->count(), "\n";
