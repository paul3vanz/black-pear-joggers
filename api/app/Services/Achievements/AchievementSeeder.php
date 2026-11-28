<?php

namespace App\Services\Achievements;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Upserts AchievementCatalogue::defaults() into a club's `achievements` rows by `code`.
 * New codes are inserted; existing ones get the catalogue's text, badge and rule (an
 * admin's `active` switch is left alone). Codes no longer in the catalogue are untouched.
 * Safe to run any number of times.
 */
class AchievementSeeder
{
    /** @return array{inserted: int, updated: int} */
    public static function seed(int $clubId): array
    {
        $now = Carbon::now();
        $inserted = 0;
        $updated = 0;

        foreach (AchievementCatalogue::defaults() as $row) {
            $values = [
                'name' => $row['name'],
                'description' => $row['description'],
                'category' => $row['category'],
                'badge' => $row['badge'],
                'level' => $row['level'],
                'rule' => $row['rule'],
                'params' => $row['params'] === null ? null : json_encode($row['params']),
                'claimable' => $row['claimable'] ? 1 : 0,
                'repeats' => $row['repeat'],
                'requires' => json_encode($row['requires']),
                'sort_order' => $row['sort_order'],
            ];

            $existing = DB::table('achievements')->where('club_id', $clubId)->where('code', $row['code'])->first();

            if ($existing) {
                $changed = false;
                foreach ($values as $key => $value) {
                    $stored = $existing->$key;
                    if (in_array($key, ['params', 'requires'], true)) {
                        // MySQL hands JSON back re-spaced: compare the decoded values.
                        $stored = json_encode(json_decode((string) $stored, true));
                        $value = json_encode(json_decode((string) $value, true));
                    }
                    if ((string) $stored !== (string) $value) {
                        $changed = true;
                        break;
                    }
                }
                if ($changed) {
                    DB::table('achievements')->where('id', $existing->id)->update($values + ['updated_at' => $now]);
                    $updated++;
                }
                continue;
            }

            DB::table('achievements')->insert($values + [
                'id' => (string) Str::orderedUuid(),
                'club_id' => $clubId,
                'code' => $row['code'],
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $inserted++;
        }

        return ['inserted' => $inserted, 'updated' => $updated];
    }
}
