<?php

namespace App\Services\Achievements;

use App\Models\Achievement;
use App\Models\Club;
use App\Models\ClubMember;
use App\Models\MemberAchievement;
use App\Models\MemberProfile;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Decides and records what a member earns (D144). Nothing else writes member_achievements.
 *
 * Something happens (a trigger), the engine looks at the club's active achievements whose
 * rule listens to that trigger, works out whether each is met and under which award key,
 * and inserts the ones not already held. unique(member_id, achievement_id, award_key) makes
 * every award idempotent, so calling it twice, or from two requests at once, is harmless.
 * It is synchronous: each check is one or two indexed counts for one member.
 *
 * Adding a rule: a constant in RULES (with the triggers that can change it) and a case in
 * evaluate(). Adding a trigger (e.g. volunteering recorded by the committee): call handle()
 * with it from wherever that is written. Awards are never taken back automatically.
 */
class AchievementEngine
{
    const ATTENDANCE_CONFIRMED = 'attendance_confirmed';
    const ACHIEVEMENT_SUBMITTED = 'achievement_submitted';
    /** Not raised yet: kept so rules can declare them (see the class comment). */
    const GROUP_LEADERSHIP_CONFIRMED = 'group_leadership_confirmed';
    const VOLUNTEER_ACTIVITY_RECORDED = 'volunteer_activity_recorded';
    const PROFILE_PHOTO_SET = 'profile_photo_set';
    const PROFILE_BIO_SAVED = 'profile_bio_saved';

    /** rule => the triggers that can change whether it is met. */
    const RULES = [
        'claim' => [],
        'attended_sessions' => [self::ATTENDANCE_CONFIRMED],
        'attended_sessions_year' => [self::ATTENDANCE_CONFIRMED],
        'led_sessions' => [self::ATTENDANCE_CONFIRMED, self::GROUP_LEADERSHIP_CONFIRMED],
        'claims_count' => [self::ACHIEVEMENT_SUBMITTED],
        'profile_photo_set' => [self::PROFILE_PHOTO_SET],
        'profile_bio_length' => [self::PROFILE_BIO_SAVED],
    ];

    /**
     * Awards whatever the trigger has made true. $context: 'year' (int) for yearly rules,
     * defaulting to the current year.
     *
     * @return MemberAchievement[] the rows earned now
     */
    public function handle(Club $club, ClubMember $member, string $trigger, array $context = []): array
    {
        $rules = array_keys(array_filter(self::RULES, fn ($triggers) => in_array($trigger, $triggers, true)));

        if (!$rules) {
            return [];
        }

        $awarded = [];

        $definitions = Achievement::where('club_id', $club->id)
            ->where('active', true)
            ->whereIn('rule', $rules)
            ->orderBy('sort_order')
            ->get();

        foreach ($definitions as $definition) {
            $key = $this->evaluate($club, $member, $definition, $context);

            if ($key !== null && ($row = $this->award($club, $member, $definition, $key, MemberAchievement::SOURCE_APP))) {
                $awarded[] = $row;
            }
        }

        return $awarded;
    }

    /**
     * A member's own submission (D145): one row per claimable definition, sharing the details.
     * Definitions already held under the same key are skipped (returned in 'already').
     * Then rules that count claims are re-checked, so one submission can earn several badges.
     *
     * @param Achievement[] $definitions claimable, active, of this club
     * @return array{created: MemberAchievement[], already: Achievement[]}
     */
    public function claim(Club $club, ClubMember $member, array $definitions, array $details, string $submissionId): array
    {
        $created = [];
        $already = [];

        foreach ($definitions as $definition) {
            $key = $this->claimKey($definition, $details);
            $row = $this->award($club, $member, $definition, $key, MemberAchievement::SOURCE_MEMBER, $details + ['submission_id' => $submissionId]);

            if ($row) {
                $created[] = $row;
            } else {
                $already[] = $definition;
            }
        }

        if ($created) {
            $created = array_merge($created, $this->handle($club, $member, self::ACHIEVEMENT_SUBMITTED));
        }

        return ['created' => $created, 'already' => $already];
    }

    /** The award key a claim is stored under. */
    public function claimKey(Achievement $definition, array $details): string
    {
        switch ($definition->repeats) {
            case Achievement::REPEAT_YEARLY:
                $date = $details['event_date'] ?? null;

                return (string) ($date ? Carbon::parse($date)->year : Carbon::now()->year);
            case Achievement::REPEAT_PER_EVENT:
                return self::eventKey($details['event_name'] ?? '');
            case Achievement::REPEAT_ALWAYS:
                return 'r:' . Str::uuid();
            default:
                return MemberAchievement::KEY_ONCE;
        }
    }

    /** "Cannon Hill parkrun " and "cannon hill  PARKRUN" are the same place. */
    public static function eventKey(string $eventName): string
    {
        $normal = preg_replace('/\s+/', ' ', mb_strtolower(trim($eventName)));

        return 'e:' . sha1($normal);
    }

    /** The award key if the definition's rule is met for the member, else null. */
    private function evaluate(Club $club, ClubMember $member, Achievement $definition, array $context): ?string
    {
        $count = (int) $definition->param('count', 1);

        switch ($definition->rule) {
            case 'attended_sessions':
                return $this->attended($club, $member)->count() >= $count ? MemberAchievement::KEY_ONCE : null;

            case 'attended_sessions_year':
                $year = (int) ($context['year'] ?? Carbon::now()->year);
                $inYear = $this->attended($club, $member)
                    ->whereBetween('session_check_ins.session_date', ["$year-01-01", "$year-12-31"])
                    ->count();

                return $inYear >= $count ? (string) $year : null;

            case 'led_sessions':
                return $this->attended($club, $member)->where('session_check_ins.led', true)->count() >= $count
                    ? MemberAchievement::KEY_ONCE
                    : null;

            case 'claims_count':
                $of = Achievement::where('club_id', $club->id)->where('code', $definition->param('of'))->value('id');

                if (!$of) {
                    return null;
                }

                $distinct = MemberAchievement::where('member_id', $member->id)
                    ->where('achievement_id', $of)
                    ->distinct()
                    ->count('award_key');

                return $distinct >= $count ? MemberAchievement::KEY_ONCE : null;

            case 'profile_photo_set':
                $profile = MemberProfile::where('club_id', $club->id)->where('member_id', $member->id)->first();

                return $profile && $profile->photo_version !== null ? MemberAchievement::KEY_ONCE : null;

            case 'profile_bio_length':
                $profile = MemberProfile::where('club_id', $club->id)->where('member_id', $member->id)->first();

                return $profile && $profile->bio !== null && mb_strlen($profile->bio) >= $count
                    ? MemberAchievement::KEY_ONCE
                    : null;
        }

        return null;
    }

    /**
     * The member's "yes, I made it" answers for runs that still exist and still
     * count towards achievements (D160): a run opted out (e.g. parkrun tourism,
     * not really a club event) still records the check-in, just earns nothing.
     */
    private function attended(Club $club, ClubMember $member)
    {
        return DB::table('session_check_ins')
            ->join('sessions', 'sessions.id', '=', 'session_check_ins.session_id')
            ->whereNull('sessions.deleted_at')
            ->where('sessions.counts_for_achievements', true)
            ->where('session_check_ins.club_id', $club->id)
            ->where('session_check_ins.member_id', $member->id)
            ->where('session_check_ins.attended', true);
    }

    /** Inserts the award unless the member already holds it under $key. Null when held. */
    private function award(Club $club, ClubMember $member, Achievement $definition, string $key, string $source, array $details = []): ?MemberAchievement
    {
        $held = MemberAchievement::where('member_id', $member->id)
            ->where('achievement_id', $definition->id)
            ->where('award_key', $key)
            ->exists();

        if ($held) {
            return null;
        }

        try {
            $row = MemberAchievement::create([
                'club_id' => $club->id,
                'member_id' => $member->id,
                'achievement_id' => $definition->id,
                'award_key' => $key,
                'source' => $source,
                'earned_at' => Carbon::now(),
            ] + array_intersect_key($details, array_flip([
                'submission_id', 'event_name', 'event_date', 'finish_time_s', 'results_url', 'notes',
            ])));
        } catch (QueryException $e) {
            // Another request got there first (the unique key).
            return null;
        }

        $row->setRelation('achievement', $definition);

        return $row;
    }
}
