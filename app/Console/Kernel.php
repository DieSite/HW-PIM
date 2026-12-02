<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('import:brinker-voorraad')->dailyAt('05:00')->timezone('Europe/Amsterdam');
        $schedule->command('import:eurogros')->dailyAt('06:00')->timezone('Europe/Amsterdam');
        $schedule->command('pricing:run-competitor-analysis')
            ->dailyAt('04:00')
            ->timezone('Europe/Amsterdam')
            ->withoutOverlapping(120)
            ->runInBackground()
            ->sendOutputTo(storage_path('logs/competitor-analysis.log'))
            ->when(fn () => config('competitor_pricing.enabled'))
            ->onFailure(function (): void {
                report(new \RuntimeException('Scheduled pricing:run-competitor-analysis exited with a failure.'));
            });
        $schedule->command('horizon:snapshot')->everyFiveMinutes();
        $schedule->command('wc:pump-sync-queue')->everyMinute()->withoutOverlapping(5);
        $schedule->command('app:import-eurogros-ean')->weeklyOn('2', '03:00')->timezone('Europe/Amsterdam');
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');
        $this->load(__DIR__.'/../../packages/Webkul/Core/src/Console/Commands');

        require base_path('routes/console.php');
    }
}
