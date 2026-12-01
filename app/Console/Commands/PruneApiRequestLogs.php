<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-032: keep the technical upload log (transactional_db.api_request_logs) for 90 days only.
// It is a raw duplicate of each upload, used for troubleshooting. The sales records themselves
// (transactions, orders, payments, X/Z ...) are never touched.
class PruneApiRequestLogs extends Command
{
    protected $signature = 'erp:prune-request-logs {--days=90}';

    protected $description = 'Delete api_request_logs entries older than N days (default 90). Sales records are not touched.';

    public function handle(): int
    {
        $days = max(30, (int) $this->option('days')); // never less than 30 days
        $cutoff = now()->subDays($days);
        $table = DB::connection('transactional_db')->table('api_request_logs');

        $maxId = (clone $table)->where('created_at', '<', $cutoff)->max('id');
        $deleted = 0;
        if ($maxId) {
            do {
                $n = DB::connection('transactional_db')->table('api_request_logs')
                    ->where('id', '<=', $maxId)->limit(5000)->delete();
                $deleted += $n;
            } while ($n > 0);
        }

        Log::info('Upload log pruned', ['older_than_days' => $days, 'cutoff' => (string) $cutoff, 'deleted' => $deleted]);
        $this->info("Deleted {$deleted} upload log entries older than {$days} days.");
        return self::SUCCESS;
    }
}
