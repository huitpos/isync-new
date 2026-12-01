<?php
// CL-106 ERP counts - rolled back. Uses the OFFICE TEST branch (4).
DB::beginTransaction();
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$plain = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write'])->plainTextToken;
$call = function ($path, $body) use ($plain) {
    $r = Illuminate\Http\Request::create('/api/erp/v1' . $path, 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
$ps = DB::table('products as p')->join('branch_product as b', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('b.branch_id', 4))
    ->leftJoin('bundle_product as x', 'x.product_id', '=', 'p.id')->whereNull('x.id')
    ->where('p.company_id', 1)->where('p.status', 'active')->where('p.cost', '>', 20)->where('b.price', '>', 0)->whereColumn('b.price', '>', 'p.cost')->limit(2)->get(['p.id', 'p.code', 'p.cost']);
[$A, $B] = [$ps[0], $ps[1]];
$st = fn ($id) => (float) DB::table('branch_product')->where('branch_id', 4)->where('product_id', $id)->value('stock');
$call('/receivings', ['erp_reference' => 'T106-R1', 'branch_id' => 4, 'approved_by' => 'C', 'lines' => [['product_code' => (int) $A->code, 'qty' => 10, 'unit_cost' => (float) $A->cost], ['product_code' => (int) $B->code, 'qty' => 4, 'unit_cost' => (float) $B->cost]]]);
sleep(1); $T = now()->format('Y-m-d H:i:s'); sleep(1);
$call('/receivings', ['erp_reference' => 'T106-R2', 'branch_id' => 4, 'approved_by' => 'C', 'lines' => [['product_code' => (int) $A->code, 'qty' => 3, 'unit_cost' => (float) $A->cost]]]);
echo "BEFORE COUNT A stock ", $st($A->id), " (10 before count time + 3 after) B ", $st($B->id), "\n";
[$s, $j] = $call('/counts', ['erp_reference' => 'T106-C1', 'branch_id' => 4, 'approved_by' => 'Approver', 'counted_at' => $T, 'count_type' => 'opening',
    'lines' => [['product_code' => (int) $A->code, 'counted_qty' => 8], ['product_code' => (int) $B->code, 'counted_qty' => 5, 'note' => 'found one']]]);
$ia = collect($j['data']['items'] ?? [])->keyBy('product_code');
echo "1 OPENING $s ", $j['message'] ?? json_encode($j), " | A: pos_at_count ", $ia[(int) $A->code]['pos_stock_at_count'] ?? '-', " counted 8 diff ", $ia[(int) $A->code]['difference'] ?? '-', " after ", $ia[(int) $A->code]['moves_after_count'] ?? '-', " new ", $st($A->id), " (expect 11) | B new ", $st($B->id), " (expect 5)\n";
echo "  totals more ", $j['data']['total_value_more'], " less ", $j['data']['total_value_less'], " net ", $j['data']['total_value_net'], " (expect less ", round(2 * $A->cost, 2), ", more ", round(1 * $B->cost, 2), ")\n";
[$s, $j] = $call('/counts', ['erp_reference' => 'T106-C1', 'branch_id' => 4, 'approved_by' => 'A', 'counted_at' => $T, 'count_type' => 'opening', 'lines' => [['product_code' => (int) $A->code, 'counted_qty' => 99]]]);
echo "2 RESEND $s ", $j['message'], " A still ", $st($A->id), "\n";
$set = DB::table('bundle_product')->value('product_id'); $inactive = DB::table('products')->where('company_id', 1)->where('status', 'inactive')->value('code');
[$s, $j] = $call('/counts', ['erp_reference' => 'T106-C2', 'branch_id' => 4, 'approved_by' => 'A', 'counted_at' => $T, 'count_type' => 'partial', 'lines' => [
    ['product_code' => (int) $A->code, 'counted_qty' => 1], ['product_code' => (int) $A->code, 'counted_qty' => 2], ['product_code' => 99999999, 'counted_qty' => 1], ['product_code' => (int) $inactive, 'counted_qty' => 3]]]);
echo "3 REFUSED $s ", $j['message'], " ", json_encode($j['problems'] ?? []), " A still ", $st($A->id), "\n";
[$s, $j] = $call('/counts', ['erp_reference' => 'T106-C3', 'branch_id' => 4, 'approved_by' => 'A', 'counted_at' => now()->addHour()->toDateTimeString(), 'count_type' => 'full', 'lines' => [['product_code' => (int) $A->code, 'counted_qty' => 1]]]);
echo "4 FUTURE TIME $s ", json_encode(array_keys($j['errors'] ?? [])), "\n";
[$s, $j] = $call('/counts', ['erp_reference' => 'T106-C4', 'branch_id' => 4, 'approved_by' => 'A', 'counted_at' => $T, 'count_type' => 'partial', 'lines' => [['product_code' => (int) $inactive, 'counted_qty' => 0], ['product_code' => (int) $B->code, 'counted_qty' => 5]]]);
echo "5 INACTIVE AT 0 + SAME QTY $s ", $j['message'] ?? '', " B ", $st($B->id), "\n";
echo "  5 lines: ", json_encode(array_map(fn ($i) => [$i['product_code'], $i['result'], $i['reason']], $j['data']['items'] ?? [])), " applied/unchanged/skipped ", $j['data']['lines_applied'] ?? '-', "/", $j['data']['lines_unchanged'] ?? '-', "/", $j['data']['lines_skipped'] ?? '-', "\n";
// sale-time rule: a sale paid before the count but uploaded after it must not be added on top
$o = DB::connection('transactional_db')->table('orders')->whereNotNull('completed_at')->where('completed_at', '<', $T)->first(['id']);
DB::table('product_count_logs')->insert(['branch_id' => 4, 'product_id' => $A->id, 'object_id' => $o->id, 'object_type' => 'sale_orders', 'old_quantity' => 11, 'new_quantity' => 10, 'created_at' => now()->addMinute(), 'updated_at' => now()]);
DB::table('product_count_logs')->insert(['branch_id' => 4, 'product_id' => $A->id, 'object_id' => 999999999, 'object_type' => 'erp_receivings', 'old_quantity' => 10, 'new_quantity' => 12, 'created_at' => now()->addMinute(), 'updated_at' => now()]);
echo "6 SALE PAID BEFORE COUNT, UPLOADED AFTER: moves after = ", App\Services\StockAtTime::movesAfter(4, $A->id, $T), " (expect 3 + 2 = 5: the late-uploaded sale is not counted as after)\n";
DB::rollBack(); echo "rolled back; counts now ", DB::table('erp_counts')->count(), "\n";
