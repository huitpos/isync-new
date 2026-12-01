<?php
use Illuminate\Support\Facades\DB;
$d = '2026-11-12';
$x = new App\Exports\SalesTransactionReportExport(3, "$d 00:00:00", "$d 23:59:59");
$rows = $x->collection();
echo "H2 Sales Transaction report: " . $rows->count() . " sales: " . $rows->pluck('receipt_number')->map(fn($r) => $r ?: '(no receipt)')->implode(', ') . " | total " . $rows->sum('net_sales') . "\n";
$items = collect(App\Support\ItemSales::rows(3, "$d 00:00:00", "$d 23:59:59"));
echo "H2 Item report: " . $items->count() . " items, net " . round($items->sum('net'), 2) . "\n";
$t = DB::connection('transactional_db')->table('transactions')->where(['branch_id' => 3, 'transaction_id' => 4])->first();
$r = app(App\Services\InventoryProcessor::class)->processMovement('transactions', $t->id, 2);
echo "old stock screen on H2 sale 4: " . json_encode($r) . "\n";
$t1 = DB::connection('transactional_db')->table('transactions')->where('branch_id', 2)->where('is_complete', 1)->whereRaw('COALESCE(completed_at, treg) < ?', ['2026-11-12 19:59:20'])->first();
echo "older H6 sale would still be allowed: " . ($t1 ? 'yes (not run)' : 'none found') . "\n";
$c = new class { use App\Http\Controllers\Concerns\AccountReceivableQueries; function t() { return $this->accountReceivableTotals(1, [2,3]); } };
echo "AR totals: " . json_encode($c->t()) . "\n";
