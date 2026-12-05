<?php

namespace App\Services\Achievements;

/**
 * The starter set of achievements (D143). Rows live in the `achievements` table, per club;
 * this list is only what `app:seed-achievements` (and the migration) upserts by `code`.
 * Adding one: add an entry here and run `php artisan app:seed-achievements {clubId}`, or insert
 * a row by hand. Nothing in the app or the engine names a code, so neither needs a release
 * unless a new `rule` or a new badge glyph is wanted.
 *
 *  category  participation | distance | exploration | contribution (picks the badge frame)
 *  badge     glyph key the app draws inside the frame (unknown keys fall back to the category's)
 *  level     short text on the badge ribbon ("10", "5K"), optional
 *  rule      how it is earned, see AchievementEngine::RULES ('claim' = only by a member's own submission)
 *  params    the rule's settings (count, of, ...)
 *  claimable a member may submit it themselves (rules other than 'claim' may be claimable too:
 *            leaders who led before the app can claim "First time leading")
 *  repeat    once | yearly | per_event (one per distinct event name) | always
 *  requires  fields a submission must carry (only 'eventName' so far)
 */
class AchievementCatalogue
{
    public static function defaults(): array
    {
        $list = [];
        $order = 0;

        $add = function (array $row) use (&$list, &$order) {
            $list[] = $row + [
                'level' => null,
                'params' => null,
                'claimable' => false,
                'repeat' => 'once',
                'requires' => [],
                'sort_order' => $order,
            ];
            $order += 10;
        };

        // Participation: from the runs members confirm they made ("Did you make it?").
        $add(['code' => 'first_session', 'name' => 'First club run', 'description' => 'Came along to your first BPJ club run. Welcome!',
            'category' => 'participation', 'badge' => 'shoe', 'level' => '1st', 'rule' => 'attended_sessions', 'params' => ['count' => 1]]);
        foreach ([10, 25, 50, 100] as $n) {
            $add(['code' => "sessions_$n", 'name' => "$n club runs", 'description' => "Made it to $n BPJ club runs.",
                'category' => 'participation', 'badge' => 'shoe', 'level' => (string) $n, 'rule' => 'attended_sessions', 'params' => ['count' => $n]]);
        }
        foreach ([10, 25, 50] as $n) {
            $add(['code' => "year_$n", 'name' => "$n runs in a year", 'description' => "Made it to $n club runs in one calendar year.",
                'category' => 'participation', 'badge' => 'calendar', 'level' => (string) $n, 'rule' => 'attended_sessions_year',
                'params' => ['count' => $n], 'repeat' => 'yearly']);
        }
        $add(['code' => 'profile_photo', 'name' => 'Say cheese', 'description' => 'Added a photo to your profile.',
            'category' => 'participation', 'badge' => 'camera', 'rule' => 'profile_photo_set']);
        $add(['code' => 'profile_bio', 'name' => 'Tell us about you', 'description' => 'Wrote a bio on your profile.',
            'category' => 'participation', 'badge' => 'quill', 'rule' => 'profile_bio_length', 'params' => ['count' => 40]]);

        // Personal running milestones: members tell us.
        $distances = [
            ['first_5k', 'First 5K', 'Ran your first 5K.', '5K'],
            ['first_10k', 'First 10K', 'Ran your first 10K.', '10K'],
            ['first_half', 'First half marathon', 'Ran your first half marathon.', '13.1'],
            ['first_marathon', 'First marathon', 'Ran your first marathon.', '26.2'],
            ['first_ultra', 'First ultra', 'Went beyond the marathon.', 'ULTRA'],
        ];
        foreach ($distances as [$code, $name, $description, $level]) {
            $add(['code' => $code, 'name' => $name, 'description' => $description, 'category' => 'distance',
                'badge' => 'road', 'level' => $level, 'rule' => 'claim', 'claimable' => true]);
        }
        $add(['code' => 'new_distance', 'name' => 'New distance', 'description' => 'Ran a distance you had never run before.',
            'category' => 'distance', 'badge' => 'star', 'level' => 'NEW', 'rule' => 'claim', 'claimable' => true, 'repeat' => 'always']);
        $add(['code' => 'pb', 'name' => 'Personal best', 'description' => 'Beat your own best time.',
            'category' => 'distance', 'badge' => 'stopwatch', 'level' => 'PB', 'rule' => 'claim', 'claimable' => true, 'repeat' => 'always']);

        // Experience and exploration.
        $add(['code' => 'first_trail', 'name' => 'First trail race', 'description' => 'Swapped the road for the trails.',
            'category' => 'exploration', 'badge' => 'mountain', 'rule' => 'claim', 'claimable' => true]);
        $add(['code' => 'first_xc', 'name' => 'First cross-country', 'description' => 'Braved the mud at your first cross-country race.',
            'category' => 'exploration', 'badge' => 'xc', 'level' => 'XC', 'rule' => 'claim', 'claimable' => true]);
        $add(['code' => 'first_track', 'name' => 'First track event', 'description' => 'Raced on the track.',
            'category' => 'exploration', 'badge' => 'track', 'rule' => 'claim', 'claimable' => true]);
        $add(['code' => 'first_overseas', 'name' => 'First overseas race', 'description' => 'Ran a race abroad.',
            'category' => 'exploration', 'badge' => 'globe', 'rule' => 'claim', 'claimable' => true]);
        $add(['code' => 'parkrun_new', 'name' => 'New parkrun', 'description' => 'Ran a parkrun you had not run before.',
            'category' => 'exploration', 'badge' => 'pin', 'rule' => 'claim', 'claimable' => true, 'repeat' => 'per_event',
            'requires' => ['eventName']]);
        foreach ([5, 10, 25] as $n) {
            $add(['code' => "parkrun_tourist_$n", 'name' => "$n parkrun locations", 'description' => "Ran parkrun at $n different locations.",
                'category' => 'exploration', 'badge' => 'pin', 'level' => (string) $n, 'rule' => 'claims_count',
                'params' => ['of' => 'parkrun_new', 'count' => $n]]);
        }

        // Club contribution.
        $add(['code' => 'first_lead', 'name' => 'First time leading', 'description' => 'Led a group on a club run. Thank you!',
            'category' => 'contribution', 'badge' => 'flag', 'level' => '1st', 'rule' => 'led_sessions', 'params' => ['count' => 1],
            'claimable' => true]);
        $add(['code' => 'lead_10', 'name' => 'Led 10 runs', 'description' => 'Led a group on 10 club runs.',
            'category' => 'contribution', 'badge' => 'flag', 'level' => '10', 'rule' => 'led_sessions', 'params' => ['count' => 10]]);
        $add(['code' => 'club_event_helper', 'name' => 'Club event helper', 'description' => 'Helped out at a club event.',
            'category' => 'contribution', 'badge' => 'hands', 'rule' => 'claim', 'claimable' => true]);
        $add(['code' => 'volunteer', 'name' => 'Volunteer', 'description' => 'Volunteered at a race or parkrun.',
            'category' => 'contribution', 'badge' => 'heart', 'rule' => 'claim', 'claimable' => true]);
        $add(['code' => 'club_contribution', 'name' => 'Club contribution', 'description' => 'Gave something back to the club.',
            'category' => 'contribution', 'badge' => 'people', 'rule' => 'claim', 'claimable' => true]);

        return $list;
    }
}
