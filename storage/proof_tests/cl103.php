<?php
// CL-103 per-function switch - rolled back.
DB::beginTransaction();
auth()->login(App\Models\User::find(2));
$sess = app('session.store'); $sess->start(); $sess->put('_token', 'x');
$go = function ($method, $url, $data = []) use ($sess) {
    $r = Illuminate\Http\Request::create($url, $method, $data + ['_token' => 'x']); $r->setLaravelSession($sess);
    $res = app()->handle($r); $err = $sess->get('error'); $sess->forget('error'); $sess->forget('errors');
    return [$res->getStatusCode(), $err ? (str_contains($err, 'done in the ERP') ? 'LOCKED' : substr($err, 0, 60)) : '-'];
};
$c = ['companySlug' => 'huit-proof'];
$b = $c + ['branchSlug' => DB::table('branches')->where('id', 3)->value('slug')];
[$s] = $go('GET', route('company.huit-api.index', $c)); echo "PAGE $s\n";
[$s] = $go('POST', route('company.huit-api.functions', $c), ['erp_fn' => ['receiving' => 1, 'prices' => 1, 'counts' => 1, 'items' => 1]]);
echo "SAVE $s ", json_encode(App\Support\ErpFunctions::all(App\Models\Company::find(1))), "\n";
echo "deliveries POST ", json_encode($go('POST', route('company.purchase-deliveries.store', $c), ['x' => 1])), "\n";
echo "deliveries GET ", json_encode($go('GET', route('company.purchase-deliveries.index', $c))), "\n";
echo "branch counts POST ", json_encode($go('POST', route('branch.product-physical-counts.store', $b), ['x' => 1])), "\n";
echo "branch transfers POST (not locked) ", json_encode($go('POST', route('branch.stock-transfer-requests.store', $b), ['x' => 1])), "\n";
echo "new item POST ", json_encode($go('POST', route('company.products.store', $c), ['name' => 'Zz'])), "\n";
$p = App\Models\Product::where('company_id', 1)->where('status', 'active')->first();
$form = ['name' => $p->name, 'description' => $p->description ?: $p->name, 'abbreviation' => $p->abbreviation, 'department_id' => $p->department_id, 'category_id' => $p->category_id, 'subcategory_id' => $p->subcategory_id,
  'uom_id' => $p->uom_id, 'delivery_uom_id' => $p->delivery_uom_id, 'item_type_id' => $p->item_type_id, 'srp' => $p->srp + 10, 'cost' => $p->cost, 'markup' => 0, 'status' => $p->status,
  'minimum_stock_level' => 0, 'maximum_stock_level' => 0, 'max_discount' => max($p->srp, $p->cost) + 10];
echo "SRP change ", json_encode($go('PUT', route('company.products.update', $c + ['product' => $p->id]), $form)), " srp now ", App\Models\Product::find($p->id)->srp, " (was {$p->srp})\n";
echo "import POST ", json_encode($go('POST', route('company.products.import', $c))), "\n";
$go('POST', route('company.huit-api.functions', $c), []);
echo "ALL OFF ", json_encode(App\Support\ErpFunctions::all(App\Models\Company::find(1))), " deliveries POST ", json_encode($go('POST', route('company.purchase-deliveries.store', $c), ['x' => 1])), "\n";
DB::rollBack(); echo "rolled back; switches now ", json_encode(App\Support\ErpFunctions::all(App\Models\Company::find(1))), "\n";
