<?php

namespace App\Services;

use App\Models\Club;
use App\Models\ClubSession;
use App\Models\SessionAttendee;
use App\Models\SessionGroup;
use App\Models\SessionSeries;
use Illuminate\Support\Carbon;

/**
 * Materialises club run sessions from their weekly series, 8 weeks ahead
 * (contract: mobile/docs/api-contract.md, "Generation rules").
 *
 * Idempotent: a run with nothing to change writes nothing, so `updated_at`
 * (and therefore the app's `?since=` sync) only moves when a row really changes.
 * Detached sessions (edited or cancelled by hand), past sessions and `notes` are never
 * touched. `coordinator_member_id` is copied from the series onto a run when it is created,
 * and again only when the series' own coordinator has just changed (D162) and the run was
 * still on the old one; otherwise a run's coordinator is its own. A future session that no longer matches
 * its series but has a group or going/maybe sign-ups is detached instead of deleted.
 * When a series edit moves an existing upcoming run (start time or venue), the people
 * signed up to it are told through RunNotifier; plain creation notifies nobody.
 */
class SessionGenerator
{
    const HORIZON_DAYS = 56; // 8 weeks

    /** A run without a stated end is treated as lasting this long (3 hours). */
    const NO_END_MINUTES = 180;

    /** @var array<int, string> club id => timezone */
    private $timezones = [];

    /**
     * @return array{created:int, updated:int, restored:int, deleted:int}
     */
    public function generateForSeries(SessionSeries $series, ?Carbon $today = null, $previousCoordinatorId = false): array
    {
        $tz = $this->timezoneFor($series->club_id);
        $todayYmd = ($today ? $today->copy()->setTimezone($tz) : Carbon::now($tz))->format('Y-m-d');
        $wanted = $series->trashed() ? [] : $this->occurrenceDates($series, $todayYmd);

        $stats = ['created' => 0, 'updated' => 0, 'restored' => 0, 'deleted' => 0];

        // Existing rows from today on, including soft-deleted ones (the unique
        // key still covers them, so a returning date is restored, not inserted).
        $existing = ClubSession::withTrashed()
            ->where('series_id', $series->id)
            ->where('occurrence_date', '>=', $todayYmd)
            ->get()
            ->keyBy(function (ClubSession $s) {
                return $s->occurrenceYmd();
            });

        foreach ($wanted as $date) {
            $fields = $this->fieldsFor($series, $date, $tz);
            $session = $existing->get($date);

            if (!$session) {
                ClubSession::create($fields + [
                    'club_id' => $series->club_id,
                    'series_id' => $series->id,
                    'occurrence_date' => $date,
                    'coordinator_member_id' => $series->coordinator_member_id,
                ]);
                $stats['created']++;

                continue;
            }

            if ($session->is_detached) {
                continue;
            }

            $wasTrashed = $session->trashed();
            $movedFrom = ['starts_at' => $session->starts_at ? $session->starts_at->copy() : null, 'venue_id' => $session->venue_id];
            $session->fill($fields);

            // The series coordinator was just changed (D162): runs still on the old one
            // (or with none) follow it; a run given its own coordinator keeps it.
            if ($previousCoordinatorId !== false
                && $previousCoordinatorId !== $series->coordinator_member_id
                && $session->coordinator_member_id === $previousCoordinatorId) {
                $session->coordinator_member_id = $series->coordinator_member_id;
            }

            if ($wasTrashed) {
                $session->restore();
                $session->save();
                $stats['restored']++;
            } elseif ($session->isDirty()) {
                $moved = $session->isDirty('starts_at') || $session->isDirty('venue_id');
                $session->save();
                $stats['updated']++;

                if ($moved) {
                    app(RunNotifier::class)->sessionChanged($session, 'changed', null, $movedFrom);
                }
            }
        }

        // Future, non-detached rows that no longer match the series.
        foreach ($existing as $date => $session) {
            if (!$session->is_detached && !$session->trashed() && !in_array($date, $wanted, true)) {
                if ($this->hasSignUps($session)) {
                    // Never wipe leaders' groups or members' RSVPs because the series moved on:
                    // keep the run as a one-off the committee can cancel or delete deliberately.
                    $session->is_detached = true;
                    $session->save();

                    continue;
                }

                $session->delete();
                $stats['deleted']++;
            }
        }

        return $stats;
    }

    /** True when the run has a live group or any going/maybe attendance. */
    private function hasSignUps(ClubSession $session): bool
    {
        return SessionGroup::where('session_id', $session->id)->exists()
            || SessionAttendee::where('session_id', $session->id)
                ->whereIn('status', [SessionAttendee::GOING, SessionAttendee::MAYBE])->exists();
    }

    /** Runs every series (soft-deleted ones too, so their future sessions are cleaned up). */
    public function generateAll(?Carbon $today = null): array
    {
        $total = ['series' => 0, 'created' => 0, 'updated' => 0, 'restored' => 0, 'deleted' => 0];

        foreach (SessionSeries::withTrashed()->orderBy('created_at')->get() as $series) {
            $stats = $this->generateForSeries($series, $today);
            $total['series']++;

            foreach ($stats as $key => $count) {
                $total[$key] += $count;
            }
        }

        return $total;
    }

    /**
     * Y-m-d dates in [today, today + 8 weeks] on the series weekday, inside
     * [valid_from, valid_until], every interval_weeks weeks counted from the
     * week (Monday start) containing valid_from.
     *
     * @return string[]
     */
    public function occurrenceDates(SessionSeries $series, string $todayYmd): array
    {
        $from = Carbon::parse($series->validFromYmd(), 'UTC')->startOfDay();
        $until = $series->validUntilYmd();
        $cursor = Carbon::parse($todayYmd, 'UTC')->startOfDay();
        $horizon = $cursor->copy()->addDays(self::HORIZON_DAYS);
        $firstWeek = $from->copy()->startOfWeek(Carbon::MONDAY);
        $interval = max(1, (int) $series->interval_weeks);

        $dates = [];

        for (; $cursor->lte($horizon); $cursor->addDay()) {
            if ($cursor->dayOfWeekIso !== (int) $series->weekday || $cursor->lt($from)) {
                continue;
            }

            if ($until !== null && $cursor->format('Y-m-d') > $until) {
                continue;
            }

            $weeks = intdiv($firstWeek->diffInDays($cursor->copy()->startOfWeek(Carbon::MONDAY)), 7);

            if ($weeks % $interval === 0) {
                $dates[] = $cursor->format('Y-m-d');
            }
        }

        return $dates;
    }

    /** The columns a series controls on one of its sessions. */
    private function fieldsFor(SessionSeries $series, string $date, string $tz): array
    {
        return [
            'title' => $series->title,
            'venue_id' => $series->venue_id,
            'group_mode' => $series->group_mode,
            'uses_routes' => (bool) $series->uses_routes,
            'counts_for_achievements' => (bool) $series->counts_for_achievements,
        ] + self::times($date, $series->startHm(), $series->duration_min === null ? null : (int) $series->duration_min, $tz);
    }

    /**
     * Club-local date + start (HH:MM) + optional duration to the session time columns.
     * The local wall-clock time is converted with the club timezone, so a
     * 19:00 run is 18:00Z in BST and 19:00Z in GMT.
     */
    public static function times(string $date, string $startHm, ?int $durationMin, string $tz): array
    {
        $starts = Carbon::createFromFormat('Y-m-d H:i', "$date $startHm", $tz)->utc();
        // No stated end: the run still counts as lasting NO_END_MINUTES for every "has it ended" rule.
        $ends = $starts->copy()->addMinutes($durationMin ?? self::NO_END_MINUTES);

        return [
            'starts_at' => $starts,
            'ends_at' => $ends,
            'local_date' => $date,
            'local_start_time' => $startHm,
            'local_end_time' => $ends->copy()->setTimezone($tz)->format('H:i'),
            'has_end' => $durationMin !== null,
        ];
    }

    private function timezoneFor(int $clubId): string
    {
        if (!isset($this->timezones[$clubId])) {
            $this->timezones[$clubId] = Club::find($clubId)->timezone ?? 'Europe/London';
        }

        return $this->timezones[$clubId];
    }
}
