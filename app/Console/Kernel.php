<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('queue:work --stop-when-empty')
            ->everyMinute();

        // CL-032: keep the technical upload log for 90 days (sales records are never touched)
        // CL-064: each Z (after the real-time stock switch) checked against what its sales moved
        $schedule->command('pos:z-stock-check')->everyTenMinutes()->withoutOverlapping();
        // CL-063: sales or Zs dated in the future = machine clock ahead
        $schedule->command('pos:clock-audit')->everyFiveMinutes()->withoutOverlapping();
        // CL-060: flag charge accounts over their limit
        $schedule->command('pos:charge-limits')->everyFiveMinutes()->withoutOverlapping();
        // CL-059: real-time stock, per sold line
        $schedule->command('pos:sale-stock')->everyMinute()->withoutOverlapping();
        // CL-042: mark Zs whose parts arrived later, so the ERP API sends them again
        $schedule->command('erp:z-changes')->everyMinute()->withoutOverlapping();
        $schedule->command('erp:apply-prices')->everyMinute()->withoutOverlapping(); // CL-094 scheduled ERP prices
        $schedule->command('erp:prune-request-logs --days=90')
            ->dailyAt('02:30')
            ->withoutOverlapping();
    }

    protected $commands = [
        \App\Console\Commands\UpdateProductAbbreviation::class,
    ];

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
