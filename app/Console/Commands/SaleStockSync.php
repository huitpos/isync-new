<?php

namespace App\Console\Commands;

use App\Services\SaleStock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// CL-059: every minute, move stock for sales (and their voids/returns) that reached or changed on the server since
// the last run, for companies with real-time stock switched on. Safe to run again: it only applies what is missing.
class SaleStockSync extends Command
{
    protected $signature = 'pos:sale-stock {--full : recheck every sale since each company\'s switch}
        {--switch-on= : company id: turn real-time stock on from now (only when every machine has done its Z)}
        {--switch-off= : company id: back to stock moving at the Z}';
    protected $description = 'Real-time stock: move branch stock per sold line';

    public function handle(SaleStock $stock): int
    {
        if ($id = $this->option('switch-on')) {
            // sales not yet in a Z would be missed by both ways: refuse until those machines do their Z
            $branchIds = DB::table('branches')->where('company_id', $id)->pluck('id');
            $open = DB::connection('transactional_db')->table('transactions')->whereIn('branch_id', $branchIds)
                ->where('is_complete', 1)->where(fn ($q) => $q->where('is_cut_off', 0)->orWhereNull('cut_off_id')->orWhereIn('cut_off_id', fn ($s) => $s->from('cut_offs')->select('cut_off_id')->whereColumn('cut_offs.branch_id', 'transactions.branch_id')->whereColumn('cut_offs.pos_machine_id', 'transactions.pos_machine_id')->where(fn ($z) => $z->whereNull('end_of_day_id')->orWhere('end_of_day_id', 0))))
                ->selectRaw('branch_id, pos_machine_id, COUNT(*) n')->groupBy('branch_id', 'pos_machine_id')->get();
            if ($open->isNotEmpty()) {
                foreach ($open as $o) $this->error("Branch $o->branch_id machine $o->pos_machine_id: $o->n sale(s) not yet in a Z");
                $this->error('Not switched. Do the Z on these machines (and let them upload), then try again.');
                return self::FAILURE;
            }
            $at = now()->format('Y-m-d H:i:s');
            DB::table('companies')->where('id', $id)->update(['stock_per_sale_from' => $at]);
            \Log::info('Real-time stock switched on', ['company_id' => $id, 'from' => $at]);
            $this->info("Real-time stock on for company $id from $at");
            return self::SUCCESS;
        }
        if ($id = $this->option('switch-off')) {
            DB::table('companies')->where('id', $id)->update(['stock_per_sale_from' => null]);
            \Log::warning('Real-time stock switched off', ['company_id' => $id]);
            $this->info("Real-time stock off for company $id (stock moves at the Z again)");
            return self::SUCCESS;
        }
        $companies = DB::table('companies')->whereNotNull('stock_per_sale_from')->pluck('stock_per_sale_from', 'id');
        if ($companies->isEmpty()) return self::SUCCESS;
        $db = DB::connection('transactional_db');
        $runStart = now()->format('Y-m-d H:i:s');
        $since = $this->option('full') ? null : Cache::get('pos_sale_stock_since');
        $start = $since ? \Carbon\Carbon::parse($since)->subMinutes(2)->format('Y-m-d H:i:s') : null;

        $keys = [];
        foreach ($companies as $companyId => $from) {
            $branchIds = DB::table('branches')->where('company_id', $companyId)->pluck('id');
            $q = $db->table('transactions')->whereIn('branch_id', $branchIds)->whereRaw('COALESCE(completed_at, treg) >= ?', [$from]);
            if ($start) $q->where('updated_at', '>=', $start);
            foreach ($q->get(['branch_id', 'pos_machine_id', 'transaction_id']) as $t) $keys["$t->branch_id|$t->pos_machine_id|$t->transaction_id"] = true;
            if ($start) { // lines that arrived or changed after their sale
                foreach ($db->table('orders')->whereIn('branch_id', $branchIds)->where('updated_at', '>=', $start)->distinct()->get(['branch_id', 'pos_machine_id', 'transaction_id']) as $o) {
                    $keys["$o->branch_id|$o->pos_machine_id|$o->transaction_id"] = true;
                }
            }
        }
        $moves = 0; $n = 0;
        foreach (array_keys($keys) as $k) {
            [$b, $m, $t] = explode('|', $k);
            $tx = $db->table('transactions')->where(['branch_id' => $b, 'pos_machine_id' => $m, 'transaction_id' => $t])->first();
            if (!$tx) continue;
            $from = SaleStock::switchFor((int) $b);
            if (!$from || (($tx->completed_at ?? $tx->treg) < $from)) continue; // before the switch: the Z handles it
            $moves += $stock->syncTransaction($tx); $n++;
        }
        Cache::forever('pos_sale_stock_since', $runStart);
        if ($moves) $this->info("Sales checked: $n, stock moves: $moves");
        return self::SUCCESS;
    }
}
