<?php

namespace App\Console\Commands;

use App\Services\ErpPricing;
use Illuminate\Console\Command;

// CL-094: applies ERP price changes scheduled for an effective time (announced increases).
class ErpApplyPrices extends Command
{
    protected $signature = 'erp:apply-prices';
    protected $description = 'Apply scheduled ERP price changes that are due';

    public function handle(): int
    {
        $n = ErpPricing::applyDue();
        if ($n) $this->info("Applied $n scheduled ERP price change(s).");
        return 0;
    }
}
