<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AppResponses;
use App\Models\Achievement;
use App\Models\ClubMember;
use App\Models\LeaderThanks;
use App\Models\MemberAchievement;
use App\Services\Achievements\AchievementEngine;
use App\Services\Achievements\AchievementPresenter;
use App\Services\NotificationPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Achievements (D144, D145): the club's catalogue, the caller's badges, claiming one
 * yourself, and other members' badge collections.
 * Contract: "Achievements, check-ins and thanks" in mobile/docs/api-contract.md.
 *
 * Members never write member_achievements directly: a claim names claimable definitions
 * and AchievementEngine decides what that earns. Everything else is awarded by the server.
 */
class AppAchievementController extends Controller
{
    use AppResponses;

    /**
     * @OA\Get(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/achievements",
     *   summary="The club's achievements (definitions), inactive ones included so earned badges still show.",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=200, description="{ items: [Achievement], serverTime }"),
     * )
     */
    public function index(Request $request)
    {
        $club = $request->attributes->get('club');
        $serverTime = $this->serverTime();

        return response()->json([
            'items' => Achievement::where('club_id', $club->id)->orderBy('sort_order')->orderBy('code')->get()
                ->map(fn ($a) => AchievementPresenter::definition($a))->all(),
            'serverTime' => NotificationPresenter::time($serverTime),
        ]);
    }

    /**
     * @OA\Get(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/achievements/mine",
     *   summary="The caller's badges (changed since ?since=, withdrawn claims as tombstones), plus progress counts.",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=200, description="{ items: [MemberAchievement], stats, serverTime }"),
     * )
     */
    public function mine(Request $request)
    {
        $club = $request->attributes->get('club');
        $member = $request->attributes->get('member');

        if (!$this->sinceIsValid($request)) {
            return $this->invalidSince();
        }

        $serverTime = $this->serverTime();
        $since = $this->since($request);
        $query = MemberAchievement::with('achievement')->where('club_id', $club->id)->where('member_id', $member->id);

        if ($since) {
            $query->withTrashed()->where('updated_at', '>=', $since);
        }

        return response()->json([
            'items' => $query->orderBy('earned_at')->get()->map(fn ($row) => AchievementPresenter::earned($row))->all(),
            'stats' => $this->stats($club, $member),
            'serverTime' => NotificationPresenter::time($serverTime),
        ]);
    }

    /**
     * @OA\Post(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/achievements/mine",
     *   summary="Claim one or more achievements yourself (no approval). Idempotent on id. Returns what was earned, including badges the claim unlocked.",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=201, description="{ items: [MemberAchievement], already: [code] } (200 on a replayed id)"),
     *   @OA\Response(response=422, description="Validation, or an achievement that cannot be claimed"),
     * )
     */
    public function store(Request $request)
    {
        $club = $request->attributes->get('club');
        $member = $request->attributes->get('member');

        $validator = $this->makeValidator($request->all(), [
            'id' => 'required|uuid',
            'achievementIds' => 'required|array|min:1|max:6',
            'achievementIds.*' => 'uuid|distinct',
            'eventName' => 'nullable|string|max:150',
            'eventDate' => 'nullable|date_format:Y-m-d|after_or_equal:1900-01-01',
            'finishTimeS' => 'nullable|integer|between:1,1209600',
            'resultsUrl' => ['nullable', 'string', 'max:500', 'regex:/^https?:\/\/\S+$/i'],
            'notes' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->validationFailed($validator);
        }

        $submissionId = strtolower($request->input('id'));
        $replayed = MemberAchievement::withTrashed()->with('achievement')
            ->where('member_id', $member->id)->where('submission_id', $submissionId)->get();

        if ($replayed->isNotEmpty()) {
            return response()->json([
                'items' => $replayed->map(fn ($row) => AchievementPresenter::earned($row))->all(),
                'already' => [],
            ]);
        }

        $eventDate = $request->input('eventDate');

        if ($eventDate && Carbon::parse($eventDate)->gt(Carbon::now()->addDay())) {
            return $this->invalid('eventDate', 'The event date cannot be in the future.');
        }

        $ids = $request->input('achievementIds');
        $definitions = Achievement::where('club_id', $club->id)->whereIn('id', $ids)->get()->keyBy('id');
        $eventName = trim((string) $request->input('eventName', ''));
        $ordered = [];

        foreach ($ids as $id) {
            $definition = $definitions->get($id);

            if (!$definition || !$definition->claimable || !$definition->active) {
                return $this->invalid('achievementIds', 'That achievement cannot be claimed.');
            }

            if (in_array('eventName', $definition->requiredFields(), true) && $eventName === '') {
                return $this->invalid('eventName', 'Add the event name for "' . $definition->name . '".');
            }

            $ordered[] = $definition;
        }

        $details = array_filter([
            'event_name' => $eventName === '' ? null : $eventName,
            'event_date' => $eventDate,
            'finish_time_s' => $request->input('finishTimeS'),
            'results_url' => $request->input('resultsUrl'),
            'notes' => trim((string) $request->input('notes', '')) ?: null,
        ], fn ($v) => $v !== null);

        $result = DB::transaction(fn () => app(AchievementEngine::class)->claim($club, $member, $ordered, $details, $submissionId));

        return response()->json([
            'items' => array_map(fn ($row) => AchievementPresenter::earned($row), $result['created']),
            'already' => array_map(fn ($d) => $d->code, $result['already']),
        ], 201);
    }

    /**
     * @OA\Delete(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/achievements/mine/{id}",
     *   summary="Withdraw a badge you claimed yourself. Badges the app awarded cannot be removed.",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=204, description="Removed (also when already removed)"),
     *   @OA\Response(response=403, description="awarded_by_app"),
     *   @OA\Response(response=404, description="Not one of yours"),
     * )
     */
    public function destroy(Request $request, $clubId, $id)
    {
        $member = $request->attributes->get('member');
        $row = MemberAchievement::withTrashed()->where('member_id', $member->id)->find($id);

        if (!$row) {
            return $this->notFound('No such badge.');
        }

        if ($row->source !== MemberAchievement::SOURCE_MEMBER) {
            return response()->json(['error' => 'awarded_by_app', 'message' => 'Badges the app awarded cannot be removed.'], 403);
        }

        if (!$row->trashed()) {
            // Free the key so the same claim can be made again.
            $row->award_key = 'x:' . $row->id;
            $row->save();
            $row->delete();
        }

        return response('', 204);
    }

    /**
     * @OA\Post(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/achievements/mine/celebrated",
     *   summary="Marks badges as celebrated so no device shows the pop-up again.",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=204, description="Done"),
     * )
     */
    public function celebrated(Request $request)
    {
        $member = $request->attributes->get('member');
        $validator = $this->makeValidator($request->all(), ['ids' => 'required|array|max:100', 'ids.*' => 'uuid']);

        if ($validator->fails()) {
            return $this->validationFailed($validator);
        }

        MemberAchievement::where('member_id', $member->id)
            ->whereIn('id', $request->input('ids'))
            ->whereNull('celebrated_at')
            ->update(['celebrated_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

        return response('', 204);
    }

    /**
     * @OA\Get(
     *   tags={"App"},
     *   path="/app/clubs/{clubId}/members/{memberId}/achievements",
     *   summary="Another member's badge collection (no private notes), and how many times they were thanked for leading.",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=200, description="{ items, thanksCount, stats }"),
     *   @OA\Response(response=404, description="Not a member of this club"),
     * )
     */
    public function member(Request $request, $clubId, $memberId)
    {
        $club = $request->attributes->get('club');
        $target = ClubMember::where('club_id', $club->id)->find($memberId);

        if (!$target) {
            return $this->notFound('No such member.');
        }

        $rows = MemberAchievement::with('achievement')->where('club_id', $club->id)->where('member_id', $target->id)
            ->orderBy('earned_at')->get();

        return response()->json([
            'items' => $rows->map(fn ($row) => AchievementPresenter::earned($row, true))->all(),
            'stats' => $this->stats($club, $target),
        ]);
    }

    /** Progress counts behind the badges. */
    private function stats($club, ClubMember $member): array
    {
        $attended = DB::table('session_check_ins')
            ->join('sessions', 'sessions.id', '=', 'session_check_ins.session_id')
            ->whereNull('sessions.deleted_at')
            ->where('session_check_ins.club_id', $club->id)
            ->where('session_check_ins.member_id', $member->id)
            ->where('session_check_ins.attended', true);
        $year = Carbon::now($club->timezone ?: 'Europe/London')->year;

        return [
            'sessionsAttended' => (clone $attended)->count(),
            'sessionsThisYear' => (clone $attended)->whereBetween('session_check_ins.session_date', ["$year-01-01", "$year-12-31"])->count(),
            'sessionsLed' => (clone $attended)->where('session_check_ins.led', true)->count(),
            'thanksReceived' => LeaderThanks::where('club_id', $club->id)->where('leader_member_id', $member->id)->count(),
        ];
    }

    private function invalid(string $field, string $message)
    {
        return response()->json([
            'error' => 'validation_failed',
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);
    }
}
