<?php

namespace App\Console\Commands;

use App\Services\TestDataCleardown;
use Illuminate\Console\Command;

/**
 * One-off: wipe groups, attendance, chat/thread history, club updates,
 * notifications, achievements and safety reports before a real launch.
 * Accounts, roles, member preferences and the runs/series themselves are
 * never touched. See App\Services\TestDataCleardown for exactly what goes.
 *
 *   php artisan app:cleardown-test-data             (dry run: shows counts only)
 *   php artisan app:cleardown-test-data --force      (actually deletes, every club)
 *   php artisan app:cleardown-test-data --club=1 --force
 */
class CleardownTestData extends Command
{
    protected $signature = 'app:cleardown-test-data {--club= : Limit to one clubs.id, default all clubs} {--force : Actually delete; without it, only counts are shown}';

    protected $description = 'Clear test groups, attendance, messages, updates, notifications and achievements before launch';

    public function handle()
    {
        $clubId = $this->option('club') !== null ? (int) $this->option('club') : null;
        $service = new TestDataCleardown();

        if (!$this->option('force')) {
            $this->warn('Dry run (pass --force to actually delete). Rows that would be removed:');
            $this->printCounts($service->counts($clubId));
            $this->info('Nothing was deleted.');

            return 0;
        }

        $this->warn('Deleting now' . ($clubId ? " for club $clubId" : ' for every club') . '...');
        $this->printCounts($service->run($clubId));
        $this->info('Done.');

        return 0;
    }

    private function printCounts(array $counts): void
    {
        foreach ($counts as $table => $count) {
            $this->line("  $table: $count");
        }
    }
}
