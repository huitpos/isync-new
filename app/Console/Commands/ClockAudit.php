<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-063: a machine that restarted with no internet cannot check its clock. A clock set FORWARD then is caught here
// when the sales arrive: a sale or Z dated later than the moment it reached the server is impossible. Logged once
// per machine per day, and the machine is marked on the machine list.
class ClockAudit extends Command
{
    protected $signature = 'pos:clock-audit';
    protected $description = 'Flag machines that send sales or Zs dated in the future';

    public function handle(): int
    {
        $db = DB::connection('transactional_db');
        $since = now()->subMinutes(15)->format('Y-m-d H:i:s');
        $rows = $db->table('transactions')->where('created_at', '>=', $since)
            ->whereRaw('COALESCE(completed_at, treg) > DATE_ADD(created_at, INTERVAL 5 MINUTE)')
            ->selectRaw("'sale' AS kind, branch_id, pos_machine_id, MAX(COALESCE(completed_at, treg)) AS dated, MIN(created_at) AS arrived, COUNT(*) AS n")
            ->groupBy('branch_id', 'pos_machine_id')->get()
            ->concat($db->table('end_of_days')->where('created_at', '>=', $since)
                ->whereRaw('generated_date > DATE_ADD(created_at, INTERVAL 5 MINUTE)')
                ->selectRaw("'Z' AS kind, branch_id, pos_machine_id, MAX(generated_date) AS dated, MIN(created_at) AS arrived, COUNT(*) AS n")
                ->groupBy('branch_id', 'pos_machine_id')->get());
        foreach ($rows as $r) {
            if (!Cache::add("clock_future_{$r->pos_machine_id}_{$r->kind}_" . now()->format('Ymd'), 1, now()->addDay())) continue;
            Log::warning('Machine sent a ' . $r->kind . ' dated in the future (clock ahead)', (array) $r);
            $offset = strtotime($r->arrived) - strtotime($r->dated); // negative = machine ahead
            DB::table('pos_machines')->where('id', $r->pos_machine_id)->update(['clock_offset_seconds' => $offset, 'clock_checked_at' => now()]);
            $this->warn("Machine $r->pos_machine_id: $r->n $r->kind(s) dated $r->dated, arrived $r->arrived");
        }
        return self::SUCCESS;
    }
}
