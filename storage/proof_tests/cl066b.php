<?php
use Illuminate\Support\Facades\DB;
$u = App\Models\User::find(2); auth()->login($u);
$co = App\Models\Company::find(1); $h6 = App\Models\Branch::find(2); $h2 = App\Models\Branch::find(3);
$st = fn ($b, $p) => (float) DB::table('branch_product')->where(['branch_id' => $b, 'product_id' => $p])->value('stock');
$p = App\Models\Product::find(8940);
$call = function ($branch, $id, $data) use ($co) {
  $r = Illuminate\Http\Request::create('/x', 'PUT', $data); $r->attributes->set('company', $co); $r->attributes->set('branch', $branch);
  app()->instance('request', $r); session()->forget(['error', 'success']);
  app(App\Http\Controllers\Branch\ProductDisposalController::class)->update($r, $co->slug, $branch->slug, (string) $id);
  return session('error') ?? 'ok';
};
DB::beginTransaction();
try {
  DB::statement('SET FOREIGN_KEY_CHECKS=0');
  $cols = collect(DB::select("select column_name c, is_nullable n, column_default d from information_schema.columns where table_schema=database() and table_name='product_disposals'"));
  $row = ['branch_id' => 2, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()];
  foreach ($cols as $c) if (!array_key_exists($c->c, $row) && $c->n === 'NO' && $c->d === null && $c->c !== 'id') $row[$c->c] = str_contains($c->c, '_id') || str_contains($c->c, '_by') ? 1 : 'TEST';
  $id = DB::table('product_disposals')->insertGetId($row);
  DB::table('product_disposal_items')->insert(['product_disposal_id' => $id, 'product_id' => $p->id, 'uom_id' => $p->uom_id, 'quantity' => 2, 'created_at' => now(), 'updated_at' => now()]);
  $a = $st(2, $p->id);
  echo "from H2 screen: " . $call($h2, $id, ['status' => 'approved']) . "\n";
  echo "approve on H6: " . $call($h6, $id, ['status' => 'approved']) . " | H6 $a -> " . $st(2, $p->id) . "\n";
  echo "reject after approve: " . $call($h6, $id, ['status' => 'rejected']) . " | H6 " . $st(2, $p->id) . "\n";
} catch (\Throwable $t) { echo "ERROR " . $t->getMessage() . "\n"; }
finally { DB::rollBack(); DB::statement('SET FOREIGN_KEY_CHECKS=1'); echo "rolled back: H6 " . $st(2, $p->id) . "\n"; }
