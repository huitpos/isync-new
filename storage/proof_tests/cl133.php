<?php
// CL-133 test: read-only additions (stock-movements, machines, stock as_of, sale-line cost). Token rolled back.
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read'])->plainTextToken;
$call = function ($m, $path, $body = []) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, $m, $body, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json']);
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
// 1 movements: hinges at H6 today (5 net sold, received 2 earlier)
[$s, $j] = $call('GET', '/stock-movements', ['branch_id' => 2, 'product_code' => 91312, 'changed_since' => '2026-11-16 00:00:00']);
echo "1 MOVES 91312 H6: $s count ", $j['count'] ?? '-', " | ", collect($j['data'] ?? [])->map(fn ($d) => $d['type'] . ' ' . $d['change'] . ' ' . ($d['reference'] ?? '-') . ' @' . ($d['unit_cost'] ?? '-') . '(' . $d['cost_source'] . ')')->implode('; '), "\n";
[$s, $j] = $call('GET', '/stock-movements', ['changed_since' => '2026-11-16 00:00:00']);
echo "2 ALL MOVES TODAY: $s count ", $j['count'] ?? '-', " types ", json_encode(collect($j['data'] ?? [])->countBy('type')), " no-ref ", collect($j['data'] ?? [])->whereNull('reference')->countBy('type')->toJson(), "\n";
[$s, $j] = $call('GET', '/stock-movements', ['after' => 999999999]);
echo "3 AFTER LAST: $s count ", $j['count'] ?? '-', "\n";
// 4 stock as_of: hinges at H6 before today's first sale vs now
$f = function ($code, $asof = null) use ($call) { [$s, $j] = $call('GET', '/stock', array_filter(['branch_id' => 2, 'product_code' => $code, 'as_of' => $asof])); return ($j['data'][0]['stock'] ?? 'n/a'); };
echo "4 AS_OF 91312: 00:00 ", $f(91312, '2026-11-16 00:00:00'), " 08:30 ", $f(91312, '2026-11-16 08:30:00'), " now ", $f(91312), " | 990007: 00:00 ", $f(990007, '2026-11-16 00:00:00'), " now ", $f(990007), "\n";
[$s, $j] = $call('GET', '/stock', ['as_of' => '2099-01-01']);
echo "5 AS_OF FUTURE refused: $s\n";
// 6 machines
[$s, $j] = $call('GET', '/machines');
echo "6 MACHINES: $s count ", $j['count'] ?? '-', "\n";
foreach ($j['data'] ?? [] as $m) echo "   ", $m['machine_id'], ' ', $m['name'], ' | contact ', $m['last_contact'] ?? '-', ' | items ', $m['last_item_download'] ?? '-', ' | last SI ', $m['last_si'] ?? '-', ' rcv ', $m['last_sale_received'] ?? '-', ' | missing ', json_encode($m['missing_si']), "\n";
// 7 sale-line cost
[$s, $j] = $call('GET', '/sales-invoices', ['date_from' => '2026-11-16', 'date_to' => '2026-11-16', 'with_items' => 1, 'limit' => 3]);
$line = collect($j['data'] ?? [])->flatMap(fn ($t) => $t['items'] ?? $t['lines'] ?? [])->first();
echo "7 SI LINE COST: $s ", $line ? json_encode(['code' => $line['code'], 'qty' => $line['qty'], 'unit_cost' => $line['unit_cost'] ?? 'MISSING', 'total_cost' => $line['total_cost'] ?? 'MISSING']) : json_encode(array_slice($j, 0, 4)), "\n";
DB::rollBack();
