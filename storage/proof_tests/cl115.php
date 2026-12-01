<?php
// CL-115..120 back-office fixes - rolled back.
DB::beginTransaction();
auth()->login(App\Models\User::find(2));
$ctl = app(App\Http\Controllers\Branch\PurchaseDeliveryController::class);
$call = function ($name, $pd) use ($ctl) { $m = new ReflectionMethod($ctl, $name); $m->setAccessible(true); return $m->invoke($ctl, $pd); };
$pdOf = function (array $lines) {
    $pd = new App\Models\PurchaseDelivery();
    $items = collect($lines)->map(function ($l) {
        $p = App\Models\Product::where('company_id', 1)->where('code', $l[0])->first();
        $i = new App\Models\PurchaseDeliveryItem(['product_id' => $p->id, 'uom_id' => $p->uom_id, 'unit_price' => $l[1], 'qty' => 1]);
        $i->setRelation('product', $p); return $i;
    });
    $pd->setRelation('items', $items); return $pd;
};
// 91312 hinges: base 150, price 300 everywhere. A cost of 400 raises prices by 400/150 -> never below. Make one branch price low first.
DB::table('branch_product')->where('product_id', DB::table('products')->where('code', 91312)->value('id'))->where('branch_id', 3)->update(['price' => 120]);
echo "1a NORMAL COST 150: ", json_encode($call('belowCost', $pdOf([[91312, 150]]))), "\n";
echo "1b BRANCH PRICE 120 < COST 140 (no rise): ", json_encode($call('belowCost', $pdOf([[91312, 140]]))), "\n";
echo "3  SET 90259 AT 2590: ", json_encode($call('setPieceReview', $pdOf([[90259, 2590]]))), "\n";
// import job
$before = DB::table('products')->where('company_id', 1)->where('code', 91312)->first();
(new App\Jobs\UpdateOrCreateProductJob(['name' => $before->name, 'company_id' => 1, 'code' => 999999, 'cost' => 1, 'srp' => 2, 'description' => 'imported desc', 'created_by' => 2]))->handle();
$after = DB::table('products')->where('id', $before->id)->first();
echo "2a EXISTING NAME: code ", $before->code, " -> ", $after->code, " cost ", $before->cost, " -> ", $after->cost, " desc '", $after->description, "'\n";
(new App\Jobs\UpdateOrCreateProductJob(['name' => strtoupper($before->name) . ' ', 'company_id' => 1, 'code' => 999998]))->handle();
(new App\Jobs\UpdateOrCreateProductJob(['name' => 'Zz Brand New Import Item', 'company_id' => 1, 'code' => 999997, 'barcode' => '91312']))->handle();
(new App\Jobs\UpdateOrCreateProductJob(['name' => 'Zz Brand New Import Item 2', 'company_id' => 1, 'code' => 999996, 'barcode' => 'ZZNEW1', 'uom_id' => 1, 'item_type_id' => 1, 'status' => 'active', 'cost' => 5, 'srp' => 9, 'abbreviation' => 'x', 'description' => 'x', 'department_id' => 1, 'category_id' => 1, 'subcategory_id' => 1]))->handle();
foreach (DB::table('product_import_results')->orderBy('id')->get() as $r) echo "   ", $r->result, " | ", $r->name, " | ", $r->reason, "\n";
// paginated with date
$r = app(App\Http\Controllers\Api\MiscController::class)->productsPaginated(Illuminate\Http\Request::create('/', 'GET', ['per_page' => 5, 'from_date' => '2026-11-16 00:00:00']), 2);
echo "5  PAGINATED WITH DATE status ", $r->getStatusCode(), " total ", json_decode($r->getContent(), true)['data']['total'] ?? '?', "\n";
DB::rollBack();
// show page
$slug = DB::table('companies')->where('id', 1)->value('slug'); $pid = DB::table('products')->where('code', 90254)->value('id');
gc_collect_cycles(); $t = microtime(true);
$r = app()->handle(Illuminate\Http\Request::create("/$slug/products/$pid", 'GET'));
echo "6  ITEM PAGE status ", $r->getStatusCode(), " ms ", round((microtime(true)-$t)*1000), " peakMB ", round(memory_get_peak_usage()/1048576), "\n";
