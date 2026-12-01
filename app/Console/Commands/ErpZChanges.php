<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// CL-042: keeps end_of_days.erp_changed_at = the latest time the Z or any of its parts changed on the server.
// Runs every minute; looks only at rows changed since the last run (first run: Zs of the last 60 days).
class ErpZChanges extends Command
{
    protected $signature = 'erp:z-changes {--full : recheck all Zs of the last 60 days}';
    protected $description = 'Mark Zs whose parts arrived or changed, so the ERP API sends them again';

    public function handle(): int
    {
        $db = DB::connection('transactional_db');
        $runStart = now()->format('Y-m-d H:i:s');
        $since = $this->option('full') ? null : Cache::get('erp_z_changes_since');
        $zs = []; // "b|m|eod" => [b, m, eod]
        $add = function ($b, $m, $e) use (&$zs) { if ($e) $zs["$b|$m|$e"] = [(int) $b, (int) $m, (int) $e]; };

        if ($since === null) {
            $from = now()->subDays(60)->format('Y-m-d H:i:s');
            foreach ($db->table('end_of_days')->where('created_at', '>=', $from)->get(['branch_id', 'pos_machine_id', 'end_of_day_id']) as $r) $add($r->branch_id, $r->pos_machine_id, $r->end_of_day_id);
            // older Zs: their own save time is enough
            $db->table('end_of_days')->whereNull('erp_changed_at')->where('created_at', '<', $from)->update(['erp_changed_at' => DB::raw('updated_at')]);
        } else {
            $start = \Carbon\Carbon::parse($since)->subMinutes(2)->format('Y-m-d H:i:s');
            foreach (['end_of_days', 'cut_offs', 'end_of_day_products', 'end_of_day_departments', 'end_of_day_payments', 'end_of_day_discounts'] as $t) {
                foreach ($db->table($t)->where('updated_at', '>=', $start)->where('end_of_day_id', '>', 0)->distinct()->get(['branch_id', 'pos_machine_id', 'end_of_day_id']) as $r) $add($r->branch_id, $r->pos_machine_id, $r->end_of_day_id);
            }
            foreach (['payments', 'discounts', 'transactions'] as $t) {
                $rows = $db->table("$t as p")->join('cut_offs as c', function ($j) {
                    $j->on('c.branch_id', '=', 'p.branch_id')->on('c.pos_machine_id', '=', 'p.pos_machine_id')->on('c.cut_off_id', '=', 'p.cut_off_id');
                })->where('p.updated_at', '>=', $start)->where('p.cut_off_id', '>', 0)->where('c.end_of_day_id', '>', 0)
                  ->distinct()->get(['c.branch_id', 'c.pos_machine_id', 'c.end_of_day_id']);
                foreach ($rows as $r) $add($r->branch_id, $r->pos_machine_id, $r->end_of_day_id);
            }
        }

        $changed = 0;
        foreach ($zs as [$b, $m, $e]) {
            $z = $db->table('end_of_days')->where(['branch_id' => $b, 'pos_machine_id' => $m, 'end_of_day_id' => $e])->first(['id', 'updated_at', 'erp_changed_at']);
            if (!$z) continue;
            $cut = $db->table('cut_offs')->where(['branch_id' => $b, 'pos_machine_id' => $m, 'end_of_day_id' => $e]);
            $cutIds = (clone $cut)->pluck('cut_off_id')->all();
            $times = [$z->updated_at, (clone $cut)->max('updated_at')];
            foreach (['end_of_day_products', 'end_of_day_departments', 'end_of_day_payments', 'end_of_day_discounts'] as $t) {
                $times[] = $db->table($t)->where(['branch_id' => $b, 'pos_machine_id' => $m, 'end_of_day_id' => $e])->max('updated_at');
            }
            if ($cutIds) foreach (['payments', 'discounts', 'transactions'] as $t) {
                $times[] = $db->table($t)->where(['branch_id' => $b, 'pos_machine_id' => $m])->whereIn('cut_off_id', $cutIds)->max('updated_at');
            }
            $latest = collect($times)->filter()->max();
            if ($latest && (!$z->erp_changed_at || $latest > $z->erp_changed_at)) {
                $db->table('end_of_days')->where('id', $z->id)->update(['erp_changed_at' => $latest]);
                $changed++;
            }
        }
        Cache::forever('erp_z_changes_since', $runStart);
        if ($changed) $this->info("Zs marked changed: $changed");
        return self::SUCCESS;
    }
}
