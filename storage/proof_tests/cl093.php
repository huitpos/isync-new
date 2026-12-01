<?php
// CL-093 test - rolled back at the end. Prints codes and counts only (no item names).
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($method, $path, $body = []) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, $method, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
[$s, $j] = $call('GET', '/products'); $f = $j['data'][0] ?? [];
echo "PRODUCTS $s count=", $j['count'], " next_after=", $j['next_after'], " fields=", implode(',', array_keys($f)), " unit_set=", isset($f['unit']) ? 'yes' : 'no', "\n";
[$s, $j] = $call('GET', '/products?after=' . $j['next_after']); echo "PAGE2 $s count=", $j['count'], "\n";
[$s, $j] = $call('GET', '/products?changed_since=' . now()->addDay()->toDateString()); echo "CHANGED_SINCE_TOMORROW $s count=", $j['count'], "\n";
[$s, $j] = $call('GET', '/products?branch_id=3&after=0'); echo "BRANCH3 $s count=", $j['count'], " all_in_branch3=", collect($j['data'])->every(fn ($p) => in_array(3, $p['branch_ids'])) ? 'yes' : 'no', "\n";

$pick = DB::table('branch_product as b')->join('products as p', 'p.id', '=', 'b.product_id')->where('b.branch_id', 3)->where('p.cost', '>', 10)->limit(2)->get(['p.id', 'p.code', 'p.cost']);
$body = ['erp_reference' => 'DR-TEST-1-SUPP', 'branch_id' => 3, 'supplier_name' => 'Test Supplier', 'delivery_number' => 'DR-TEST-1', 'received_on' => now()->toDateString(), 'approved_by' => 'Test Checker',
    'lines' => [['product_code' => (int) $pick[0]->code, 'qty' => 3, 'unit_cost' => (float) $pick[0]->cost], ['product_code' => (int) $pick[1]->code, 'qty' => 2, 'unit_cost' => (float) $pick[1]->cost]]];
[$s, $j] = $call('POST', '/receivings', $body);
echo "POST_BY_CODE $s ", $j['message'] ?? json_encode($j), " lines=", json_encode(array_map(fn ($l) => [$l['code'], $l['result'], !empty($l['name']), $l['unit'] !== null], $j['data']['lines'] ?? [])), " dr=", $j['data']['delivery_number'] ?? '', "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'DR-TEST-2', 'branch_id' => 3, 'approved_by' => 'x', 'lines' => [['product_code' => 99999999, 'qty' => 1, 'unit_cost' => 1]]]); echo "UNKNOWN_CODE $s ", $j['message'], "\n";
[$s, $j] = $call('POST', '/receivings', ['erp_reference' => 'DR-TEST-3', 'branch_id' => 3, 'approved_by' => 'x', 'lines' => [['qty' => 1, 'unit_cost' => 1]]]); echo "NO_ITEM $s ", json_encode(array_keys($j['errors'] ?? [])), "\n";

$p = DB::table('products')->where('company_id', 1)->where('name', 'like', '% %')->first(['id', 'code', 'name']);
$variant = '  ' . strtoupper(str_replace(' ', '  ', $p->name)) . ' .';
$hit = App\Support\ProductName::sameAs(1, $variant); echo "NEAR_COPY found=", $hit ? "code {$hit->code}" : 'none', " (expect {$p->code})\n";
echo "SELF_EDIT_OK ", App\Support\ProductName::sameAs(1, $p->name, $p->id) ? 'blocked(wrong)' : 'allowed', "\n";
echo "NEW_NAME ", App\Support\ProductName::sameAs(1, 'Zz Proof Test Item 123') ? 'blocked(wrong)' : 'allowed', "\n";
$v = Validator::make(['name' => $variant], ['name' => [App\Support\ProductName::rule(1)]]); echo "RULE fails=", $v->fails() ? 'yes' : 'no', "\n";

try { DB::table('products')->insert(['company_id' => 1, 'code' => $p->code, 'name' => 'Zz dup code test', 'description' => 'x', 'abbreviation' => 'x', 'created_at' => now(), 'updated_at' => now()]); echo "CODE_LOCK insert allowed (WRONG)\n"; }
catch (\Throwable $e) { echo "CODE_LOCK refused: ", str_contains($e->getMessage(), 'products_company_code_unique') ? 'unique lock' : substr($e->getMessage(), 0, 120), "\n"; }
DB::rollBack(); echo "rolled back; erp_receivings rows now ", DB::table('erp_receivings')->count(), "\n";
