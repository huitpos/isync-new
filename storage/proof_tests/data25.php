<?php
// DATA-25: H6 opening stock = live "Stock Master List" Nov 17 (after the Z), loaded through the ERP count function as an
// opening count; inactive items left out (their stock untouched); duplicates' stock already added to the kept item;
// then the inactive duplicates' H6 stock set to 0 (logged); 92465 price = live.
$in = json_decode(file_get_contents('/tmp/h6open.json'), true);
$active = DB::table('products')->where('company_id', 1)->where('status', 'active')->pluck('code')->map(fn ($c) => (int) $c)->flip();
$lines = collect($in['lines'])->filter(fn ($l) => isset($active[$l['product_code']]))->values()->all();
echo "lines in file ", count($in['lines']), ", sent (active only) ", count($lines), "\n";
$user = DB::table('users')->where('email', 'huit-api-company-1@integration.invalid')->first();
$tok = App\Models\User::find($user->id)->createToken('huit', ['huit:read', 'huit:write']);
$r = Illuminate\Http\Request::create('/api/erp/v1/counts', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $tok->plainTextToken, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
    json_encode(['erp_reference' => 'H6-OPENING-20261117', 'branch_id' => 2, 'approved_by' => 'Hernando - live Stock Master List Nov 17 after Z', 'counted_at' => '2026-11-17 18:00:00', 'count_type' => 'opening', 'lines' => $lines]));
$res = app()->handle($r); $j = json_decode($res->getContent(), true);
$tok->accessToken->delete();
echo "count: ", $res->getStatusCode(), " ", json_encode(array_intersect_key($j ?? [], array_flip(['success', 'message', 'problems', 'summary']))), "\n";
if ($res->getStatusCode() >= 300) return;
$now = now();
$dups = DB::table('products')->whereIn('code', $in['dups'])->pluck('id');
$rows = DB::table('branch_product')->where('branch_id', 2)->whereIn('product_id', $dups)->where('stock', '<>', 0)->get(['id', 'product_id', 'stock']);
foreach ($rows as $b) {
    DB::table('product_count_logs')->insert(['branch_id' => 2, 'product_id' => $b->product_id, 'uom_id' => DB::table('products')->where('id', $b->product_id)->value('uom_id'), 'object_id' => 0, 'object_type' => 'duplicate_zeroed_data25', 'pos_machine_id' => null, 'old_quantity' => $b->stock, 'new_quantity' => 0, 'created_at' => $now, 'updated_at' => $now]);
    DB::table('branch_product')->where('id', $b->id)->update(['stock' => 0, 'updated_at' => $now]);
}
echo "inactive duplicates zeroed at H6: ", $rows->count(), "\n";
$pid = DB::table('products')->where('code', 92465)->value('id');
$old = DB::table('branch_product')->where('branch_id', 2)->where('product_id', $pid)->value('price');
DB::table('price_change_logs')->insert(['product_id' => $pid, 'branch_id' => 2, 'old_price' => $old, 'new_price' => 330, 'source' => 'live_sync', 'note' => 'DATA-25 H6 price = live (Nov 17)', 'created_at' => $now]);
DB::table('branch_product')->where('branch_id', 2)->where('product_id', $pid)->update(['price' => 330, 'updated_at' => $now]);
$s = DB::table('erp_count_items as i')->join('erp_counts as c', 'c.id', '=', 'i.erp_count_id')->where('c.erp_reference', 'H6-OPENING-20261117')
    ->selectRaw("count(*) n, sum(i.result='skipped') skipped, sum(abs(i.difference)>0.0001) changed, round(sum(i.difference_value),2) value_diff, sum(i.moves_after<>0) moved_after")->first();
echo "result: ", json_encode($s), "\n";
echo "H6 stock now: nonzero ", DB::table('branch_product')->where('branch_id', 2)->where('stock', '<>', 0)->count(), ", negative ", DB::table('branch_product')->where('branch_id', 2)->where('stock', '<', 0)->count(), "\n";
