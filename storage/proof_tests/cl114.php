<?php
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read'])->plainTextToken;
$call = function ($path) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json']);
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
[$s, $j] = $call('/stock?branch_id=2&changed_since=2026-11-16 08:00:00');
echo "STOCK H6 changed today $s count=", $j['count'] ?? '?', " ", json_encode(collect($j['data'] ?? [])->map(fn ($r) => [$r['product_code'], $r['stock'], $r['in_sets']])->values()), "\n";
[$s, $j] = $call('/stock?branch_id=2&negative=1');
echo "NEGATIVE H6 $s count=", $j['count'] ?? '?', " first: ", json_encode(collect($j['data'] ?? [])->take(3)->map(fn ($r) => [$r['product_code'], $r['stock']])->values()), "\n";
[$s, $j] = $call('/products?changed_since=2026-11-16 00:20:00');
$d = collect($j['data']);
echo "PRODUCTS $s door set branches[2].stock=", json_encode(collect($d->firstWhere('code', 990008)['branches'])->firstWhere('branch_id', 2)['stock'] ?? 'x'), " panel=", json_encode(collect($d->firstWhere('code', 990007)['branches'])->firstWhere('branch_id', 2)['stock'] ?? 'x'), "\n";
DB::rollBack();
