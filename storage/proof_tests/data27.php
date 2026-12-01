<?php
// DATA-27: 2 H2 (Positive) items missing in iSync, added on proof for H2 and H6 (Hernando). New codes after the highest
// code; grouping/unit/price copied from the closest iSync item (price to be confirmed); H2 stock = Positive figure, H6 0.
$items = [
  ['Sunrise Diamond Cutting Wheel S205', 'Sunrise Diamond Cutting Disc S-201', 'S-205', 118],
  ['White Sand ELF (Vibro)', 'White Sand ELF', 'WSEV', -25],
];
$now = now();
DB::transaction(function () use ($items, $now) {
  foreach ($items as [$name, $like, $barcode, $h2]) {
    if (DB::table('products')->where('company_id', 1)->where('name', $name)->exists()) { echo "$name exists\n"; continue; }
    $t = App\Models\Product::where('company_id', 1)->where('name', $like)->where('status', 'active')->first();
    if (!$t) { echo "template not found: $like\n"; continue; }
    $code = (int) DB::table('products')->where('code', '<', 990000)->max('code') + 1;
    $p = $t->replicate();
    $p->code = $code; $p->name = $name; if (array_key_exists('description', $p->getAttributes())) $p->description = $name;
    if (array_key_exists('barcode', $p->getAttributes())) $p->barcode = DB::table('products')->where('barcode', $barcode)->exists() ? null : $barcode;
    if (array_key_exists('sku', $p->getAttributes())) $p->sku = null;
    $p->created_at = $now; $p->updated_at = $now; $p->saveQuietly();
    foreach ([2, 3, 4] as $b) {
      $row = (array) DB::table('branch_product')->where('product_id', $t->id)->where('branch_id', $b)->first();
      if (!$row) continue;
      unset($row['id']);
      $stock = $b === 3 ? $h2 : 0;
      DB::table('branch_product')->insert(array_merge($row, ['product_id' => $p->id, 'stock' => $stock, 'created_at' => $now, 'updated_at' => $now]));
      if ($stock != 0) DB::table('product_count_logs')->insert(['branch_id' => $b, 'product_id' => $p->id, 'uom_id' => $p->uom_id, 'object_id' => 0, 'object_type' => 'opening_h2_positive', 'pos_machine_id' => null, 'old_quantity' => 0, 'new_quantity' => $stock, 'created_at' => $now, 'updated_at' => $now]);
    }
    $u = DB::table('unit_of_measurements')->where('id', $p->uom_id)->value('name');
    $prices = DB::table('branch_product')->where('product_id', $p->id)->pluck('price', 'branch_id')->toJson();
    echo "$code $name | from {$t->code} {$t->name} | unit $u | prices $prices | H2 stock $h2\n";
  }
});
