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
        // Annual platform fee renewals and suspensions (CR s3.2 steps 11-12).
        $schedule->command('fees:renew')->dailyAt('07:00')->withoutOverlapping();
        $schedule->command('payments:remind')->everyThirtyMinutes()->withoutOverlapping();
        // Platform fee payments QPay confirmed while the payer's session had expired.
        $schedule->command('fees:reconcile')->everyTenMinutes()->withoutOverlapping();
    }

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
