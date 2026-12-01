<?php
// DATA-23: add the 4 items created on live on Nov 16 (94261-94264), same codes, grouping per master v2, cost/SRP per live H6 export.
$items = [
  [94261, 'WB PPR Male Adaptor 2"', 'Plumbing', 'Plumbing', 'Local', 409.85, 650.0, '%PPR Male Adaptor%'],
  [94262, 'WB PPR Elbow Plain 2"', 'Plumbing', 'Plumbing', 'Local', 81.6, 147.0, '%PPR Elbow Plain%'],
  [94263, 'Channel Bar 2"x4" HD (49kls)', 'Steel Materials', 'Steel Materials', 'Local', 2950.0, 3480.0, 'Channel Bar%'],
  [94264, 'Deformed Bar 16mm (9m) GR.40', 'Deformed Bar', 'Deformed Bar', 'Local', 643.9681, 684.0081, 'Deformed Bar%'],
];
$now = now();
DB::transaction(function () use ($items, $now) {
  foreach ($items as [$code, $name, $dept, $cat, $sub, $cost, $srp, $like]) {
    if (DB::table('products')->where('code', $code)->exists()) { echo "$code exists\n"; continue; }
    $t = App\Models\Product::where('company_id', 1)->where('name', 'like', $like)->where('status', 'active')->orderBy('id', 'desc')->first();
    $d = DB::table('departments')->where('company_id', 1)->where('name', $dept)->value('id');
    $c = DB::table('categories')->where('company_id', 1)->where('department_id', $d)->where('name', $cat)->whereNull('deleted_at')->min('id');
    $s = DB::table('subcategories')->where('category_id', $c)->where('name', $sub)->whereNull('deleted_at')->min('id')
       ?? DB::table('subcategories')->insertGetId(['company_id' => 1, 'category_id' => $c, 'name' => $sub, 'description' => '', 'status' => 'active', 'created_by' => 2, 'created_at' => $now, 'updated_at' => $now]);
    $u = DB::table('unit_of_measurements')->where('company_id', 1)->where('name', 'PC')->value('id');
    $p = $t->replicate();
    $p->code = $code; $p->name = $name; if (isset($p->description)) $p->description = $name;
    $p->department_id = $d; $p->category_id = $c; $p->subcategory_id = $s; $p->uom_id = $u;
    $p->cost = $cost; $p->srp = $srp; if (isset($p->barcode)) $p->barcode = null; if (isset($p->sku)) $p->sku = null;
    $p->created_at = $now; $p->updated_at = $now;
    $p->saveQuietly();
    foreach ([2, 3, 4] as $b) {
      $row = (array) DB::table('branch_product')->where('product_id', $t->id)->where('branch_id', $b)->first();
      if (!$row) continue;
      unset($row['id']);
      $row = array_merge($row, ['product_id' => $p->id, 'stock' => 0, 'price' => $srp, 'cost' => $cost, 'created_at' => $now, 'updated_at' => $now]);
      DB::table('branch_product')->insert($row);
    }
    echo "$code added from template {$t->code} ({$t->name}) dept $d cat $c sub $s\n";
  }
});
