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
        // 保持期限を過ぎた請求CSV/PDF/ZIPの削除（個人情報の保持最小化）
        $schedule->command('billing:cleanup-exports')->dailyAt('03:30');

        // p-yoyaku から前日分の送迎実績を取り込む
        $schedule->command('yoyaku:import-actuals')->dailyAt('04:00');
        $schedule->command('yoyaku:refresh-billing-reservations')->dailyAt('05:00')->timezone('Asia/Tokyo')->withoutOverlapping();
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
