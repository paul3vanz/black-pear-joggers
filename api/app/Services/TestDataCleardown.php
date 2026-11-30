<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * One-off: clears what testers did in the app before a real launch, while
 * keeping accounts, roles, member preferences and the runs/series themselves.
 *
 * Left alone on purpose:
 *   - clubs, session_series, sessions, venues, event_locations, session_routes
 *     (the runs themselves; routes are run configuration, not test content)
 *   - club_members (accounts and roles), member_logins, users, athletes, memberships
 *   - member_preferences, notification_preferences (pacing/unit/push settings)
 *   - member_profiles, member_photos (bio, goals, photo)
 *   - achievements (the club's badge catalogue; member_achievements is the earned/test data)
 *   - devices, member_link_attempts
 *
 * !! Deletion order matters: children before the session_groups/posts rows they
 * !! reference (the same foreign-key-safe ordering AccountDeletion uses). The
 * !! query builder is used on purpose so soft-deleted rows are really removed.
 */
class TestDataCleardown
{
    /** Tables cleared, in foreign-key-safe order (children first). */
    public const TABLES = [
        'group_messages',
        'group_thread_states',
        'leader_messages',
        'leader_thread_states',
        'leader_thread_members',
        'post_comments',
        'post_thread_states',
        'post_receipts',
        'posts',
        'notifications',
        'member_achievements',
        'session_check_ins',
        'leader_thanks',
        'member_blocks',
        'content_reports',
        'member_series_prefs',
        'session_attendees',
        'session_group_leaders',
        'session_groups',
    ];

    /** Row counts per table, for a dry run. Pass $clubId to scope to one club. */
    public function counts(?int $clubId = null): array
    {
        $counts = [];

        foreach (self::TABLES as $table) {
            $counts[$table] = $this->scoped($table, $clubId)->count();
        }

        return $counts;
    }

    /** Deletes every row in self::TABLES (optionally scoped to one club), in one transaction. */
    public function run(?int $clubId = null): array
    {
        return DB::transaction(function () use ($clubId) {
            $deleted = [];

            foreach (self::TABLES as $table) {
                $deleted[$table] = $this->scoped($table, $clubId)->delete();
            }

            return $deleted;
        });
    }

    private function scoped(string $table, ?int $clubId)
    {
        $query = DB::table($table);

        if ($clubId !== null) {
            $query->where('club_id', $clubId);
        }

        return $query;
    }
}
