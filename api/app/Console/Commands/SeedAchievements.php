<?php

namespace App\Console\Commands;

use App\Services\Achievements\AchievementSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Adds or updates a club's achievements from AchievementCatalogue (D144), by code.
 * Safe to run any number of times; an admin's active/inactive switch is kept.
 *
 *   php artisan app:seed-achievements 1
 */
class SeedAchievements extends Command
{
    protected $signature = 'app:seed-achievements {clubId : clubs.id}';

    protected $description = "Add or update a club's achievements from the catalogue in code";

    public function handle()
    {
        $clubId = (int) $this->argument('clubId');

        if (!DB::table('clubs')->where('id', $clubId)->exists()) {
            $this->error("No club $clubId.");

            return 1;
        }

        $result = AchievementSeeder::seed($clubId);
        $this->info("Club $clubId: {$result['inserted']} added, {$result['updated']} updated.");

        return 0;
    }
}
