<?php
// CL-107 transfers, adjustments, repacks, consignment - rolled back. H6 (2) -> OFFICE TEST (4).
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($path, $body) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
$ps = DB::table('products as p')->join('branch_product as b', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('b.branch_id', 2))
    ->leftJoin('bundle_product as x', 'x.product_id', '=', 'p.id')->whereNull('x.id')
    ->where('p.company_id', 1)->where('p.status', 'active')->where('b.cost', '>', 20)->limit(3)->get(['p.id', 'p.code']);
[$A, $B, $C] = [$ps[0], $ps[1], $ps[2]];
$row = fn ($b, $id) => DB::table('branch_product')->where('branch_id', $b)->where('product_id', $id)->first(['stock', 'cost']);
$a6 = $row(2, $A->id); $a4 = $row(4, $A->id);
$now = now()->toDateTimeString();
[$s, $j] = $call('/transfers/dispatch', ['erp_reference' => 'T107-TR1', 'from_branch_id' => 2, 'to_branch_id' => 4, 'approved_by' => 'D', 'dispatched_at' => $now,
    'lines' => [['product_code' => (int) $A->code, 'qty' => 5], ['product_code' => (int) $B->code, 'qty' => 2]]]);
echo "1 DISPATCH $s ", $j['message'] ?? json_encode($j), " | H6 A {$a6->stock}->", $row(2, $A->id)->stock, "\n";
[$s, $j] = $call('/transfers/receive', ['erp_reference' => 'T107-TR1', 'approved_by' => 'R', 'received_at' => $now, 'lines' => [['product_code' => (int) $A->code, 'qty_received' => 4]]]);
$l = collect($j['data']['lines'] ?? [])->keyBy('product_code');
echo "2 RECEIVE $s ", $j['message'] ?? json_encode($j), " | TST A {$a4->stock}->", $row(4, $A->id)->stock, " cost ", $row(4, $A->id)->cost, " (H6 cost {$a6->cost}) | lost A ", $l[(int) $A->code]['lost_in_transfer'] ?? '-', " lost B ", $l[(int) $B->code]['lost_in_transfer'] ?? '-', "\n";
[$s, $j] = $call('/transfers/receive', ['erp_reference' => 'T107-TR1', 'approved_by' => 'R', 'received_at' => $now, 'lines' => []]); echo "3 RECEIVE AGAIN $s ", $j['message'], "\n";
[$s, $j] = $call('/transfers/receive', ['erp_reference' => 'T107-NOPE', 'approved_by' => 'R', 'received_at' => $now, 'lines' => []]); echo "4 RECEIVE WITHOUT DISPATCH $s ", json_encode($j['problems'] ?? []), "\n";
[$s, $j] = $call('/transfers/dispatch', ['erp_reference' => 'T107-TR2', 'from_branch_name' => 'Huit 3 (not on POS)', 'to_branch_id' => 4, 'approved_by' => 'D', 'dispatched_at' => $now, 'lines' => [['product_code' => (int) $C->code, 'qty' => 3]]]);
echo "5 FROM OUTSIDE WITHOUT COST $s ", json_encode($j['problems'] ?? []), "\n";
$c4 = $row(4, $C->id)->stock;
$call('/transfers/dispatch', ['erp_reference' => 'T107-TR2', 'from_branch_name' => 'Huit 3 (not on POS)', 'to_branch_id' => 4, 'approved_by' => 'D', 'dispatched_at' => $now, 'lines' => [['product_code' => (int) $C->code, 'qty' => 3, 'unit_cost' => 50]]]);
[$s, $j] = $call('/transfers/receive', ['erp_reference' => 'T107-TR2', 'approved_by' => 'R', 'received_at' => $now, 'lines' => [['product_code' => (int) $C->code, 'qty_received' => 3]]]);
echo "6 FROM OUTSIDE $s TST C $c4->", $row(4, $C->id)->stock, "\n";
$b6 = $row(2, $B->id)->stock;
[$s, $j] = $call('/stock-adjustments', ['erp_reference' => 'T107-ADJ1', 'branch_id' => 2, 'approved_by' => 'A', 'happened_at' => $now, 'reason' => 'freebie', 'note' => 'promo', 'lines' => [['product_code' => (int) $B->code, 'qty' => 1]]]);
echo "7 FREEBIE $s ", $j['message'] ?? json_encode($j), " H6 B $b6->", $row(2, $B->id)->stock, " value ", $j['data']['value'] ?? '-', "\n";
[$s, $j] = $call('/stock-adjustments', ['erp_reference' => 'T107-ADJ2', 'branch_id' => 2, 'approved_by' => 'A', 'happened_at' => $now, 'reason' => 'found', 'lines' => [['product_code' => (int) $B->code, 'qty' => 2]]]);
echo "8 FOUND $s H6 B ", $row(2, $B->id)->stock, "\n";
[$s, $j] = $call('/stock-adjustments', ['erp_reference' => 'T107-ADJ3', 'branch_id' => 2, 'approved_by' => 'A', 'happened_at' => $now, 'reason' => 'stolen', 'lines' => [['product_code' => (int) $B->code, 'qty' => 2]]]);
echo "9 BAD REASON $s ", json_encode(array_keys($j['errors'] ?? [])), "\n";
$inact = DB::table('products')->where('company_id', 1)->where('status', 'inactive')->value('code');
[$s, $j] = $call('/stock-adjustments', ['erp_reference' => 'T107-ADJ4', 'branch_id' => 2, 'approved_by' => 'A', 'happened_at' => $now, 'reason' => 'supplier_return', 'dr_reference' => 'DR-1', 'back_order_no' => 'BO-9', 'lines' => [['product_code' => (int) $inact, 'qty' => 1]]]);
echo "10 RETURN OF INACTIVE ITEM $s ", $j['message'] ?? json_encode($j), "\n";
$cr6 = $row(2, $C->id); $a6b = $row(2, $A->id);
[$s, $j] = $call('/repacks', ['erp_reference' => 'T107-RP1', 'branch_id' => 2, 'approved_by' => 'A', 'happened_at' => $now, 'lines' => [['from_code' => (int) $A->code, 'qty_out' => 1, 'to_code' => (int) $C->code, 'qty_in' => 10]]]);
echo "11 REPACK $s ", $j['message'] ?? json_encode($j), " | A {$a6b->stock}->", $row(2, $A->id)->stock, " C {$cr6->stock}->", $row(2, $C->id)->stock, " C cost {$cr6->cost}->", $row(2, $C->id)->cost, " (in-cost per unit ", round($a6b->cost / 10, 4), ")\n";
[$s, $j] = $call('/repacks', ['erp_reference' => 'T107-RP1', 'branch_id' => 2, 'approved_by' => 'A', 'happened_at' => $now, 'lines' => [['from_code' => (int) $A->code, 'qty_out' => 1, 'to_code' => (int) $C->code, 'qty_in' => 10]]]); echo "12 REPACK AGAIN $s ", $j['message'], "\n";
[$s, $j] = $call('/receivings', ['erp_reference' => 'T107-CONS', 'branch_id' => 4, 'approved_by' => 'C', 'consignment' => true, 'lines' => [['product_code' => (int) $C->code, 'qty' => 1, 'unit_cost' => 50]]]);
echo "13 CONSIGNMENT RECEIVING $s consignment=", json_encode($j['data']['consignment'] ?? null), "\n";
DB::rollBack(); echo "rolled back; transfers now ", DB::table('erp_transfers')->count(), "\n";
