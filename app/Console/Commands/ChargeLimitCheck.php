<?php

namespace App\Console\Commands;

use App\Support\ChargeBalance;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-060: the machine checks the limit from what it knows; two machines or an offline machine can still let a
// charge past it. This catches that on the server: an account over its limit is flagged and logged once.
class ChargeLimitCheck extends Command
{
    protected $signature = 'pos:charge-limits';
    protected $description = 'Flag charge accounts whose unpaid charges are over their limit';

    public function handle(): int
    {
        $accounts = DB::table('charge_accounts')->get(['id', 'name', 'branch_id', 'credit_limit', 'over_limit_at']);
        $bal = ChargeBalance::unpaid($accounts->pluck('id')->all());
        foreach ($accounts as $a) {
            $over = ($bal[$a->id] ?? 0) > (float) $a->credit_limit + 0.004;
            if ($over && !$a->over_limit_at) {
                DB::table('charge_accounts')->where('id', $a->id)->update(['over_limit_at' => now()]);
                Log::warning('Charge account over its limit', ['charge_account_id' => $a->id, 'branch_id' => $a->branch_id, 'limit' => (float) $a->credit_limit, 'unpaid' => $bal[$a->id]]);
                $this->warn("Account $a->id over its limit");
            } elseif (!$over && $a->over_limit_at) {
                DB::table('charge_accounts')->where('id', $a->id)->update(['over_limit_at' => null]);
                Log::info('Charge account back within its limit', ['charge_account_id' => $a->id, 'unpaid' => $bal[$a->id] ?? 0]);
            }
        }
        // a charge with no customer cannot be collected: log each one once
        $orphans = DB::connection('transactional_db')->table('transactions')->where('is_account_receivable', 1)->where('is_complete', 1)
            ->where('is_void', 0)->where('is_account_receivable_redeem', 0)->where(fn ($q) => $q->whereNull('charge_account_id')->orWhere('charge_account_id', 0))
            ->get(['branch_id', 'pos_machine_id', 'transaction_id', 'net_sales']);
        foreach ($orphans as $o) {
            $k = "charge_no_customer_{$o->branch_id}_{$o->pos_machine_id}_{$o->transaction_id}";
            if (\Cache::add($k, 1, now()->addYears(5))) {
                Log::warning('Charge with no customer account', (array) $o);
                $this->warn("Charge with no customer: branch $o->branch_id machine $o->pos_machine_id sale $o->transaction_id");
            }
        }
        return self::SUCCESS;
    }
}
