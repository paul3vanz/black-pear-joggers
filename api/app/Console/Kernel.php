<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Laravel\Lumen\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        'App\Console\Commands\QueueFetchAthletes',
        'App\Console\Commands\QueueFetchPerformances',
        'App\Console\Commands\QueueFetchRankings',
        'App\Console\Commands\QueueFetchMemberships',
        'App\Console\Commands\QueueFetchPayments',
        'App\Console\Commands\QueueProcessRegistrations',
        'App\Console\Commands\QueueUpdatePersonalBests',
        'App\Console\Commands\StartDatabaseCleanup',
        'App\Console\Commands\SetMemberRole',
        'App\Console\Commands\GenerateSessions',
        'App\Console\Commands\SendTestPush',
        'App\Console\Commands\SendReminders',
        'App\Console\Commands\ImportEventLocations',
        'App\Console\Commands\BackfillEventRegions',
        'App\Console\Commands\MigrateFollows',
        'App\Console\Commands\SeedAchievements',
        'App\Console\Commands\CleardownTestData',
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('queue:registrations')->dailyAt('00:00');
        $schedule->command('queue:fetch:memberships')->everySixHours();
        $schedule->command('queue:fetch:payments')->everySixHours();
        // One job per athlete covers both the performances and the handicap,
        // because both are read off the same page. queue:fetch:performances
        // and queue:fetch:rankings still work on their own, by hand.
        $schedule->command('queue:fetch:athletes')->dailyAt('01:00');
        $schedule->command('queue:work --stop-when-empty')->dailyAt('05:00');
        // Push notifications: needs host cron running `php artisan schedule:run` every minute.
        $schedule->command('queue:work --queue=notifications --stop-when-empty --max-time=50')
            ->everyMinute();
        $schedule->command('queue:fetch:updatepersonalbests')->dailyAt('07:00');
        $schedule->command('db:cleanup')->dailyAt('23:00');
        // Club runs: materialise sessions 8 weeks ahead from their weekly series (idempotent).
        $schedule->command('app:generate-sessions')->hourly();
        // Run reminders and leaders-needed alerts (idempotent). The lock expires after 9 minutes so a
        // crashed run can never block the next ones.
        $schedule->command('app:send-reminders')->everyTenMinutes()->withoutOverlapping(9);
    }
}
