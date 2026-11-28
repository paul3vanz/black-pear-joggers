<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesGroups;
use App\Models\ClubMember;
use App\Models\ClubSession;
use App\Models\LeaderThanks;
use App\Models\SessionAttendee;
use App\Models\SessionCheckIn;
use App\Models\SessionGroupLeader;
use App\Services\Achievements\AchievementEngine;
use App\Services\Achievements\AchievementPresenter;
use App\Services\NotificationCategories;
use App\Services\NotificationPresenter;
use App\Services\NotificationService;
use App\Services\ThreadAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * "Did you make it?" (D143) and thanking leaders (D146).
 * Contract: "Achievements, check-ins and thanks" in mobile/docs/api-contract.md.
 */
class AppCheckInController extends Controller
{
    use ManagesGroups;

    /** How long after a run starts members can say (or correct) whether they made it. */
    const WINDOW_DAYS = 7;

    /**
     * @OA\Put(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/sessions/{sessionId}/check-in",
     *   summary="Say whether you made it to a run (from its start until 7 days later). Signing up is not needed. Returns the check-in and any achievements it earned.",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=200, description="{ checkIn, awarded: [MemberAchievement] }"),
     *   @OA\Response(response=404, description="No such run"),
     *   @OA\Response(response=409, description="session_cancelled | not_started | check_in_closed"),
     *   @OA\Response(response=422, description="attended must be true or false"),
     * )
     */
    public function update(Request $request, $clubId, $sessionId)
    {
        $club = $request->attributes->get('club');
        $member = $request->attributes->get('member');
        $session = $this->findSession($club, $sessionId);

        if (!$session) {
            return $this->notFound('No such run.');
        }

        $validator = $this->makeValidator($request->all(), ['attended' => 'required|boolean']);

        if ($validator->fails()) {
            return $this->validationFailed($validator);
        }

        if ($bad = $this->checkInClosed($session)) {
            return $bad;
        }

        // Their group: the one they lead, else the one they said they were going with.
        $led = $this->groupLedIn($session, $member);
        $rsvp = SessionAttendee::where('session_id', $session->id)->where('member_id', $member->id)
            ->whereIn('status', [SessionAttendee::GOING, SessionAttendee::MAYBE])->first();
        $attended = filter_var($request->input('attended'), FILTER_VALIDATE_BOOLEAN);

        $row = SessionCheckIn::firstOrNew(['session_id' => $session->id, 'member_id' => $member->id]);
        $row->fill([
            'club_id' => $club->id,
            'group_id' => $led ? $led->id : ($rsvp ? $rsvp->group_id : null),
            'session_date' => $session->localDateYmd(),
            'attended' => $attended,
            'led' => $attended && $led !== null,
            'source' => SessionCheckIn::SOURCE_MEMBER,
            'confirmed_at' => Carbon::now(),
        ]);
        $row->save();

        $awarded = $attended
            ? app(AchievementEngine::class)->handle($club, $member, AchievementEngine::ATTENDANCE_CONFIRMED, [
                'year' => (int) substr($session->localDateYmd(), 0, 4),
            ])
            : [];

        return response()->json([
            'checkIn' => AchievementPresenter::checkIn($row, $this->thankedIds([$row->session_id], $member)[$row->session_id] ?? []),
            'awarded' => array_map(fn ($a) => AchievementPresenter::earned($a), $awarded),
        ]);
    }

    /**
     * @OA\Get(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/check-ins",
     *   summary="The caller's check-ins: changed since ?since=, else the last 30 days.",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=200, description="{ items: [CheckIn], serverTime }"),
     * )
     */
    public function index(Request $request)
    {
        $club = $request->attributes->get('club');
        $member = $request->attributes->get('member');

        if (!$this->sinceIsValid($request)) {
            return $this->invalidSince();
        }

        $serverTime = $this->serverTime();
        $since = $this->since($request);
        $query = SessionCheckIn::where('club_id', $club->id)->where('member_id', $member->id);

        if ($since) {
            $query->where('updated_at', '>=', $since);
        } else {
            $query->where('session_date', '>=', Carbon::now()->subDays(30)->format('Y-m-d'));
        }

        $rows = $query->orderBy('updated_at')->get();
        $thanked = $this->thankedIds($rows->pluck('session_id')->all(), $member);

        return response()->json([
            'items' => $rows->map(fn ($row) => AchievementPresenter::checkIn($row, $thanked[$row->session_id] ?? []))->all(),
            'serverTime' => NotificationPresenter::time($serverTime),
        ]);
    }

    /**
     * @OA\Post(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/sessions/{sessionId}/thanks",
     *   summary="Thank a leader (or the coordinator) of a run you made it to, with an optional note only they see. Saying it again updates the note.",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=201, description="Thanks sent (200 when updating an earlier one)"),
     *   @OA\Response(response=404, description="No such run"),
     *   @OA\Response(response=409, description="not_checked_in: say you made it first"),
     *   @OA\Response(response=422, description="leaderMemberId is not a leader of this run, or is you"),
     * )
     */
    public function thank(Request $request, $clubId, $sessionId)
    {
        $club = $request->attributes->get('club');
        $member = $request->attributes->get('member');
        $session = $this->findSession($club, $sessionId);

        if (!$session) {
            return $this->notFound('No such run.');
        }

        $validator = $this->makeValidator($request->all(), [
            'leaderMemberId' => 'required|uuid',
            'message' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->validationFailed($validator);
        }

        $leaderId = $request->input('leaderMemberId');

        if ($leaderId === $member->id) {
            return $this->invalidField('leaderMemberId', 'You cannot thank yourself, but well done!');
        }

        if (!in_array($leaderId, self::leaderIdsOf($session), true)) {
            return $this->invalidField('leaderMemberId', 'That member did not lead this run.');
        }

        $attended = SessionCheckIn::where('session_id', $session->id)->where('member_id', $member->id)
            ->where('attended', true)->exists();

        if (!$attended) {
            return response()->json([
                'error' => 'not_checked_in',
                'message' => 'Say you made it to this run first.',
            ], 409);
        }

        $message = trim((string) $request->input('message', ''));
        $row = LeaderThanks::firstOrNew([
            'session_id' => $session->id,
            'from_member_id' => $member->id,
            'leader_member_id' => $leaderId,
        ]);
        $isNew = !$row->exists;
        $row->fill(['club_id' => $club->id, 'message' => $message === '' ? null : $message]);
        $row->save();

        if ($isNew) {
            $this->notifyLeader($club, $session, $member, $leaderId, $row->message);
        }

        return response()->json([
            'id' => $row->id,
            'sessionId' => $row->session_id,
            'leaderMemberId' => $row->leader_member_id,
            'message' => $row->message,
            'createdAt' => NotificationPresenter::time($row->created_at),
        ], $isNew ? 201 : 200);
    }

    /**
     * @OA\Get(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/thanks",
     *   summary="Thanks the caller has received for leading (newest first, up to 100), with their notes. Only the leader sees these.",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=200, description="{ items, count }"),
     * )
     */
    public function received(Request $request)
    {
        $club = $request->attributes->get('club');
        $member = $request->attributes->get('member');

        $base = LeaderThanks::where('club_id', $club->id)->where('leader_member_id', $member->id);
        $rows = (clone $base)->with('session')->orderByDesc('created_at')->limit(100)->get();
        $names = self::shortNames($rows->pluck('from_member_id')->unique()->all());

        return response()->json([
            'items' => $rows->map(function (LeaderThanks $row) use ($names) {
                $session = $row->session;

                return [
                    'id' => $row->id,
                    'sessionId' => $row->session_id,
                    'sessionTitle' => $session ? $session->title : null,
                    'sessionDate' => $session ? $session->localDateYmd() : null,
                    'fromMemberId' => $row->from_member_id,
                    'fromName' => $names[$row->from_member_id] ?? 'Member',
                    'message' => $row->message,
                    'createdAt' => NotificationPresenter::time($row->created_at),
                ];
            })->all(),
            'count' => $base->count(),
        ]);
    }

    /** Confirmed leaders of the run's live groups, and its coordinator. */
    public static function leaderIdsOf(ClubSession $session): array
    {
        $ids = SessionGroupLeader::where('status', SessionGroupLeader::CONFIRMED)
            ->whereIn('group_id', $session->groups()->select('id'))
            ->pluck('member_id')
            ->all();

        if ($session->coordinator_member_id) {
            $ids[] = $session->coordinator_member_id;
        }

        return array_values(array_unique($ids));
    }

    /** member id => "Sam B." */
    public static function shortNames(array $memberIds): array
    {
        $names = [];
        $rows = DB::table('club_members')
            ->leftJoin('athletes', 'athletes.id', '=', 'club_members.athlete_id')
            ->whereIn('club_members.id', $memberIds)
            ->get(['club_members.id', 'athletes.first_name', 'athletes.last_name']);

        foreach ($rows as $row) {
            $names[$row->id] = ThreadAccess::shortName($row->first_name, $row->last_name);
        }

        return $names;
    }

    /** 409 when the run cannot be checked into now, else null. */
    private function checkInClosed(ClubSession $session)
    {
        if ($session->isCancelled()) {
            return response()->json(['error' => 'session_cancelled', 'message' => 'This run was cancelled.'], 409);
        }

        $now = Carbon::now();

        if ($session->starts_at->gt($now)) {
            return response()->json(['error' => 'not_started', 'message' => 'You can say you made it once the run has started.'], 409);
        }

        if ($session->starts_at->copy()->addDays(self::WINDOW_DAYS)->lt($now)) {
            return response()->json([
                'error' => 'check_in_closed',
                'message' => 'It is too long ago to change whether you made it to this run.',
            ], 409);
        }

        return null;
    }

    /** session id => leader ids the member has thanked on it. */
    private function thankedIds(array $sessionIds, ClubMember $member): array
    {
        $out = [];

        if (!$sessionIds) {
            return $out;
        }

        foreach (LeaderThanks::where('from_member_id', $member->id)->whereIn('session_id', $sessionIds)->get() as $row) {
            $out[$row->session_id][] = $row->leader_member_id;
        }

        return $out;
    }

    private function notifyLeader($club, ClubSession $session, ClubMember $from, string $leaderId, ?string $message): void
    {
        $name = self::shortNames([$from->id])[$from->id] ?? 'A member';
        $body = $message !== null ? "\u{201C}$message\u{201D}" : 'Thanks for leading ' . $session->title . '!';

        try {
            app(NotificationService::class)->notifyMembers(
                $club,
                [$leaderId],
                NotificationCategories::THANKS,
                "$name says thanks for leading",
                $body,
                ['route' => '/profile/achievements', 'sessionId' => $session->id],
                false,
                ['dedupeKey' => 'thanks:' . $session->id . ':' . $from->id, 'onDuplicate' => 'skip']
            );
        } catch (\Throwable $e) {
            // A thank-you must never fail because a push could not be queued.
            Log::warning('Thanks notification failed: ' . $e->getMessage());
        }
    }
}
