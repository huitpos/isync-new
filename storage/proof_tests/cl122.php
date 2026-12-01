<?php
foreach ([90708, 990007, 91312, 90254] as $code) {
    $p = App\Models\Product::where('company_id', 1)->where('code', $code)->first();
    $u = App\Support\ProductUsage::of($p);
    echo $code, " used=", $u['used'] ? 'yes' : 'no', " sales=", $u['sales'], " moves=", $u['moves'], " docs=", json_encode($u['documents']), " sets=", json_encode($u['piece_of_sets']), " erp=", $u['erp'] ? 'y' : 'n', "\n";
}
$never = App\Models\Product::where('company_id', 1)->whereNotExists(fn ($q) => $q->from('product_count_logs')->whereColumn('product_count_logs.product_id', 'products.id'))->first();
$u = App\Support\ProductUsage::of($never); echo "no-moves item ", $never->code, " used=", $u['used'] ? 'yes' : 'no', "\n";
echo "items with no stock movement: ", App\Models\Product::where('company_id', 1)->whereNotExists(fn ($q) => $q->from('product_count_logs')->whereColumn('product_count_logs.product_id', 'products.id'))->count(), "\n";
$slug = DB::table('companies')->where('id', 1)->value('slug'); auth()->login(App\Models\User::find(2));
$r = app()->handle(Illuminate\Http\Request::create("/$slug/products/" . $never->id, 'GET'));
echo "PAGE ", $r->getStatusCode(), " shows: ", str_contains($r->getContent(), 'Used in iSync') ? 'yes' : 'NO', "\n";
