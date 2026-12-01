<?php
// CL-059b: undo the H2 Z #1 deduction that ran through the item-list path (stock was already moved per sale).
use Illuminate\Support\Facades\DB;
$repo = app(App\Repositories\ProductRepository::class); $branch = App\Models\Branch::find(3);
$logs = DB::table('product_count_logs')->where(['branch_id' => 3, 'pos_machine_id' => 6, 'object_id' => 1, 'object_type' => 'end_of_days'])->get();
foreach ($logs as $l) {
  $qty = (float) $l->old_quantity - (float) $l->new_quantity;
  $ok = $repo->updateBranchQuantity(App\Models\Product::find($l->product_id), $branch, 1, 'end_of_days_undo', $qty, null, 'add', null, 6);
  echo "product $l->product_id: put back $qty " . ($ok ? 'done' : 'skipped') . "\n";
}
foreach (DB::table('branch_product')->where('branch_id', 3)->where('stock', '<>', 0)->get(['product_id', 'stock']) as $r) echo "stock $r->product_id = $r->stock\n";
