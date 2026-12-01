<?php

namespace App\Console\Commands;

use App\Services\SaleStock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-064: after the real-time stock switch the Z no longer moves stock, but its item list is still the machine's own
// count of what was sold. 10 minutes after a Z arrives, compare it item by item with what that Z's sales moved one by
// one (sold lines minus voided ones; returns count minus). Any difference = a sale that did not reach the server,
// moved twice, or a line changed after the fact. Result kept per Z; differences logged.
class ZStockCheck extends Command
{
    protected $signature = 'pos:z-stock-check {--z= : recheck one Z (end_of_days row id)}';
    protected $description = 'Compare each Z item list with the stock its sales moved (real-time stock)';

    public function handle(): int
    {
        $db = DB::connection('transactional_db');
        $q = $db->table('end_of_days');
        if ($z = $this->option('z')) {
            $q->where('id', $z);
        } else {
            $done = DB::table('z_stock_checks')->pluck('end_of_day_row_id')->all();
            $q->where('created_at', '<=', now()->subMinutes(10))->whereNotIn('id', $done ?: [0]);
        }
        foreach ($q->get() as $z) {
            $switch = SaleStock::switchFor((int) $z->branch_id);
            if (!$switch || (string) $z->generated_date < $switch) continue; // Z still deducts the old way
            $this->checkZ($db, $z);
        }
        return self::SUCCESS;
    }

    private function checkZ($db, $z): void
    {
        $m = ['branch_id' => $z->branch_id, 'pos_machine_id' => $z->pos_machine_id];
        // the Z's own item list (each line once)
        $zItems = $db->query()->fromSub($db->table('end_of_day_products')->where($m)->where('end_of_day_id', $z->end_of_day_id)
            ->groupBy('end_of_day_product_id', 'product_id')->select('product_id', DB::raw('MAX(qty) qty')), 'x')
            ->groupBy('product_id')->pluck(DB::raw('SUM(qty)'), 'product_id');
        // the Z's sales: those in its X readings
        $cutOffs = $db->table('cut_offs')->where($m)->where('end_of_day_id', $z->end_of_day_id)->pluck('cut_off_id');
        $txIds = $cutOffs->isEmpty() ? collect() : $db->table('transactions')->where($m)->whereIn('cut_off_id', $cutOffs)->where('is_cut_off', 1)->distinct()->pluck('transaction_id');
        // what those sales moved, per product, for the sold product itself (bundle contents / raw links follow it)
        $moved = [];
        if ($txIds->isNotEmpty()) {
            $lines = $db->table('orders')->where($m)->whereIn('transaction_id', $txIds)
                ->where(fn ($w) => $w->whereNull('bundle_order_id')->orWhere('bundle_order_id', 0))
                ->groupBy('transaction_id', 'order_id')->selectRaw('MIN(id) ref, MAX(product_id) product_id, MAX(qty) qty')->get();
            foreach ($lines as $l) {
                // CL-105: a set moves only its pieces, so look for its first piece's move
                $checkId = DB::table('bundle_product')->where('product_id', $l->product_id)->orderBy('id')->value('included_product_id') ?: $l->product_id;
                $logs = DB::table('product_count_logs')->where(['branch_id' => $z->branch_id, 'product_id' => $checkId, 'object_id' => $l->ref, 'pos_machine_id' => $z->pos_machine_id])
                    ->whereIn('object_type', [SaleStock::SALE, SaleStock::REVERT])->pluck('object_type')->all();
                $net = (in_array(SaleStock::SALE, $logs) ? 1 : 0) - (in_array(SaleStock::REVERT, $logs) ? 1 : 0);
                if ($net) $moved[$l->product_id] = ($moved[$l->product_id] ?? 0) + $net * (float) $l->qty;
            }
        }
        $diffs = [];
        foreach (array_unique(array_merge(array_keys($zItems->all()), array_keys($moved))) as $pid) {
            $zq = round((float) ($zItems[$pid] ?? 0), 4); $mq = round((float) ($moved[$pid] ?? 0), 4);
            if (abs($zq - $mq) > 0.0001) {
                $diffs[] = ['product_id' => (int) $pid, 'product' => DB::table('products')->where('id', $pid)->value('name'), 'z_qty' => $zq, 'moved_by_sales' => $mq];
            }
        }
        DB::table('z_stock_checks')->updateOrInsert(['end_of_day_row_id' => $z->id], [
            'branch_id' => $z->branch_id, 'pos_machine_id' => $z->pos_machine_id, 'end_of_day_id' => $z->end_of_day_id,
            'matched' => empty($diffs), 'items_checked' => count($zItems) ?: count($moved),
            'differences' => $diffs ? json_encode($diffs) : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($diffs) {
            Log::warning('Z stock check: Z items differ from the stock its sales moved', ['branch_id' => $z->branch_id, 'pos_machine_id' => $z->pos_machine_id, 'end_of_day_id' => $z->end_of_day_id, 'differences' => $diffs]);
            $this->warn("Z {$z->end_of_day_id} (branch {$z->branch_id}, machine {$z->pos_machine_id}): " . count($diffs) . ' item(s) differ');
        } else {
            $this->info("Z {$z->end_of_day_id} (branch {$z->branch_id}, machine {$z->pos_machine_id}): matched, " . count($zItems) . ' item(s)');
        }
    }
}
