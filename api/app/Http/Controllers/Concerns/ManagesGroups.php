<?php

namespace App\Http\Controllers\Concerns;

use App\Models\ClubSession;
use App\Models\SessionAttendee;
use App\Models\SessionGroup;
use App\Models\SessionGroupLeader;

/**
 * Shared by the Phase 4 controllers (groups, attendance, plan).
 */
trait ManagesGroups
{
    use AppResponses;

    /** Committee and admin run the whole schedule. */
    protected function isManager($member): bool
    {
        return $member->hasRole('committee', 'admin');
    }

    /** Committee, admin, or the coordinator of this run. */
    protected function isManagerOrCoordinator($member, ClubSession $session): bool
    {
        return $this->isManager($member)
            || ($session->coordinator_member_id !== null && $session->coordinator_member_id === $member->id);
    }

    protected function isLeaderOf(SessionGroup $group, $member): bool
    {
        return SessionGroupLeader::where('group_id', $group->id)
            ->where('member_id', $member->id)
            ->where('status', SessionGroupLeader::CONFIRMED)
            ->exists();
    }

    /**
     * Someone leading a group is going on that run, so mark them as attending it.
     * An existing response keeps its per-run pace; "not going" or "maybe" becomes
     * "going". Stepping down later removes them from the group again (D109).
     */
    protected function attendAsLeader($club, ClubSession $session, SessionGroup $group, $member): void
    {
        $this->attendInGroup($club, $session, $group, $member);
    }

    /**
     * Marks the member going in the group (a leader of their group, or the member who just
     * added an event). Same rules as attendAsLeader: an existing row keeps its per-run pace.
     */
    protected function attendInGroup($club, ClubSession $session, SessionGroup $group, $member): void
    {
        $row = SessionAttendee::firstOrNew(['session_id' => $session->id, 'member_id' => $member->id]);
        $row->fill([
            'club_id' => $club->id,
            'status' => SessionAttendee::GOING,
            'group_id' => $group->id,
        ]);
        $row->save();
    }

    /**
     * The live group of this run the member confirmed-leads, other than $except (D108), or null.
     * Leaderless and event groups never count: only a confirmed leader row on a live group does.
     */
    protected function groupLedIn(ClubSession $session, $member, ?SessionGroup $except = null): ?SessionGroup
    {
        $query = SessionGroup::where('session_id', $session->id)
            ->whereIn('id', SessionGroupLeader::where('member_id', $member->id)
                ->where('status', SessionGroupLeader::CONFIRMED)->select('group_id'));

        if ($except) {
            $query->where('id', '!=', $except->id);
        }

        return $query->orderBy('created_at')->first();
    }

    /** 409 already_leading carrying the group the member already leads in this run. */
    protected function alreadyLeading(SessionGroup $group, ?string $message = null)
    {
        return response()->json([
            'error' => 'already_leading',
            'message' => $message ?? 'You are already leading a group on this run.',
            'groupId' => $group->id,
        ], 409);
    }

    /** A live session of this club, or null. */
    protected function findSession($club, $id): ?ClubSession
    {
        return ClubSession::where('club_id', $club->id)->find($id);
    }

    /** 409 for a cancelled or finished run, else null. */
    protected function closedResponse(ClubSession $session)
    {
        if ($session->isCancelled()) {
            return response()->json(['error' => 'session_cancelled', 'message' => 'This run has been cancelled.'], 409);
        }

        if ($session->hasEnded()) {
            return response()->json(['error' => 'session_past', 'message' => 'This run has already finished.'], 409);
        }

        return null;
    }

    protected function invalidField(string $field, string $message)
    {
        return response()->json([
            'error' => 'validation_failed',
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);
    }

    /**
     * Combination rules shared by group and preference/attendance paces.
     * Returns a 422 response or null. $unit is the pace unit, $from/$to the range.
     */
    protected function checkPaceRange($unit, $from, $to, string $prefix = 'pace')
    {
        if (($from !== null || $to !== null) && $unit === null) {
            return $this->invalidField($prefix . 'Unit', $prefix . 'Unit is required when a pace is given.');
        }

        if ($to !== null && $from === null) {
            return $this->invalidField($prefix . 'FromS', $prefix . 'FromS is required when ' . $prefix . 'ToS is given.');
        }

        if ($from !== null && $to !== null && (int) $from > (int) $to) {
            return $this->invalidField($prefix . 'ToS', $prefix . 'FromS (the faster end) must not exceed ' . $prefix . 'ToS.');
        }

        return null;
    }
}
