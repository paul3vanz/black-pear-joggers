<?php

require_once __DIR__ . '/AppGroupsBase.php';

use App\Models\ClubMember;
use App\Models\MemberLogin;
use App\Models\SessionAttendee;
use App\Models\SessionGroup;
use App\Models\SessionGroupLeader;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * Committee and admin can name the leader of a group (POST /groups/{id}/leaders with memberId) and
 * take one off (DELETE /groups/{id}/leaders/{memberId}), e.g. for a leader who is not on the app yet.
 */
class AppManagerSetLeaderTest extends AppGroupsBase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    private function leaders(SessionGroup $group): array
    {
        return SessionGroupLeader::where('group_id', $group->id)->where('status', 'confirmed')->pluck('member_id')->all();
    }

    public function testCommitteeSetsAnotherMemberAsLeader()
    {
        $s = $this->session();
        $g = $this->group($s);
        $before = $this->sessionUpdatedAt($s);
        $this->tick(60);

        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['memberId' => $this->plain->id]);

        $this->assertSame(200, $status);
        $this->assertSame('active', $body['status']);
        $this->assertSame([$this->plain->id], array_column($body['leaders'], 'memberId'));
        $this->assertSame('leader', $body['leaders'][0]['role']);
        $this->assertSame([$this->plain->id], $this->leaders($g));
        // Not the caller: the committee member did not become a leader.
        $this->assertNull(SessionAttendee::where('member_id', $this->committee->id)->first());

        $row = SessionAttendee::where('session_id', $s->id)->where('member_id', $this->plain->id)->first();
        $this->assertSame('going', $row->status);
        $this->assertSame($g->id, $row->group_id);
        $this->assertGreaterThan($before, $this->sessionUpdatedAt($s));
    }

    public function testAdminAndAChosenCoLeaderWork()
    {
        $s = $this->session();
        $g = $this->group($s, [$this->leaderB]);

        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'admin', ['memberId' => $this->plain->id, 'role' => 'co_leader']);

        $this->assertSame(200, $status);
        $this->assertEqualsCanonicalizing([$this->leaderB->id, $this->plain->id], array_column($body['leaders'], 'memberId'));
    }

    public function testASettingAMemberWhoWasWithdrawnReconfirmsThem()
    {
        $s = $this->session();
        $g = $this->group($s);
        SessionGroupLeader::create([
            'club_id' => 1, 'group_id' => $g->id, 'member_id' => $this->plain->id,
            'status' => 'withdrawn', 'withdrawn_at' => Carbon::now(),
        ]);

        [$status] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['memberId' => $this->plain->id]);

        $this->assertSame(200, $status);
        $this->assertSame(1, SessionGroupLeader::where('group_id', $g->id)->count());
        $this->assertSame([$this->plain->id], $this->leaders($g));
    }

    public function testOnlyCommitteeAndAdminMayNameSomeoneElse()
    {
        $s = $this->session();
        $g = $this->group($s);

        foreach (['plain', 'leaderB', 'coord'] as $sub) {
            [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", $sub, ['memberId' => $this->leaderA->id]);

            $this->assertSame(403, $status, $sub);
            $this->assertSame('forbidden', $body['error']);
        }

        $this->assertSame([], $this->leaders($g));
        $this->assertSame('needs_leader', SessionGroup::find($g->id)->status);
    }

    public function testNamingYourselfStillJustJoins()
    {
        $s = $this->session();
        $g = $this->group($s);

        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'plain', ['memberId' => $this->plain->id]);

        $this->assertSame(200, $status);
        $this->assertSame([$this->plain->id], array_column($body['leaders'], 'memberId'));
    }

    public function testUnknownAndMalformedMembers()
    {
        $s = $this->session();
        $g = $this->group($s);

        [$status] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['memberId' => (string) Str::uuid()]);
        $this->assertSame(404, $status);

        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['memberId' => 'not-a-uuid']);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('memberId', $body['errors']);

        $this->assertSame([], $this->leaders($g));
    }

    public function testTheChosenMemberCannotLeadTwoGroupsOfOneRun()
    {
        $s = $this->session();
        $other = $this->group($s, [$this->plain]);
        $g = $this->group($s);

        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['memberId' => $this->plain->id]);

        $this->assertSame(409, $status);
        $this->assertSame('already_leading', $body['error']);
        $this->assertSame($other->id, $body['groupId']);
        $this->assertStringContainsString('Pat', $body['message']);
        $this->assertStringNotContainsString('You are', $body['message']);
    }

    public function testAGroupWithALeaderRefusesASecondLeaderRole()
    {
        $s = $this->session();
        $g = $this->group($s, [$this->leaderB]);

        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['memberId' => $this->plain->id]);

        $this->assertSame(409, $status);
        $this->assertSame('leader_exists', $body['error']);
        $this->assertSame([$this->leaderB->id], $this->leaders($g));
    }

    public function testAClosedRunStaysClosed()
    {
        $g = $this->group($this->pastSession());

        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['memberId' => $this->plain->id]);

        $this->assertSame(409, $status);
        $this->assertSame('session_past', $body['error']);
    }

    /** An athlete who has never linked: no club_members row, no login. */
    private function unlinkedAthlete(int $id = 301, string $first = 'Sam', string $last = 'Bee'): int
    {
        $this->makeAthlete(['id' => $id, 'urn' => 2000000 + $id, 'athlete_id' => $id, 'po10_guid' => null, 'first_name' => $first, 'last_name' => $last]);
        $this->registerAthlete(2000000 + $id);

        return $id;
    }

    private function memberRows(int $athleteId)
    {
        return ClubMember::withTrashed()->where('club_id', 1)->where('athlete_id', $athleteId);
    }

    public function testCommitteeSetsSomeoneWhoHasNeverLinkedByAthleteId()
    {
        $s = $this->session();
        $g = $this->group($s);
        $athlete = $this->unlinkedAthlete();
        $this->assertSame(0, $this->memberRows($athlete)->count());

        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['athleteId' => $athlete]);

        $this->assertSame(200, $status);
        $this->assertSame('active', $body['status']);
        $this->assertSame('Sam Bee', $body['leaders'][0]['displayName']);

        $member = $this->memberRows($athlete)->sole();
        $this->assertSame('Sam Bee', $member->display_name);
        $this->assertSame('active', $member->status);
        $this->assertSame([], $member->roles);
        $this->assertSame([$member->id], $this->leaders($g));
        $row = SessionAttendee::where('session_id', $s->id)->where('member_id', $member->id)->first();
        $this->assertSame('going', $row->status);
        $this->assertSame($g->id, $row->group_id);
        $this->assertSame(0, MemberLogin::where('member_id', $member->id)->count());
    }

    public function testWhenTheyLinkLaterTheAppReusesThatMemberAndKeepsTheLeadership()
    {
        $s = $this->session();
        $g = $this->group($s);
        $athlete = $this->unlinkedAthlete();
        $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['athleteId' => $athlete]);
        $memberId = $this->memberRows($athlete)->sole()->id;

        [$status, $body] = $this->link('sam-login', 2000000 + $athlete);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(1, $this->memberRows($athlete)->count());
        $this->assertSame([$memberId], $this->leaders($g));
        $this->assertSame(1, MemberLogin::where('member_id', $memberId)->count());
    }

    public function testAnAthleteWhoAlreadyHasAMemberRowUsesIt()
    {
        $s = $this->session();
        $g = $this->group($s);

        [$status] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['athleteId' => 201]); // plain's athlete

        $this->assertSame(200, $status);
        $this->assertSame(1, $this->memberRows(201)->count());
        $this->assertSame([$this->plain->id], $this->leaders($g));
    }

    public function testOnlyCommitteeAndAdminMayNameAnAthleteAndNothingIsCreated()
    {
        $s = $this->session();
        $g = $this->group($s);
        $athlete = $this->unlinkedAthlete();

        foreach (['plain', 'leaderB', 'coord'] as $sub) {
            [$status] = $this->api('POST', "/groups/{$g->id}/leaders", $sub, ['athleteId' => $athlete]);
            $this->assertSame(403, $status, $sub);
        }

        $this->assertSame(0, $this->memberRows($athlete)->count());
        $this->assertSame([], $this->leaders($g));
    }

    public function testUnknownAthleteBothIdsAndDeletedAccounts()
    {
        $s = $this->session();
        $g = $this->group($s);

        [$status] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['athleteId' => 999999]);
        $this->assertSame(404, $status);

        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['athleteId' => 'abc']);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('athleteId', $body['errors']);

        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['athleteId' => 201, 'memberId' => $this->plain->id]);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('athleteId', $body['errors']);

        // Someone who deleted their account is not brought back.
        $this->plain->delete();
        [$status] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['athleteId' => 201]);
        $this->assertSame(404, $status);
        $this->assertNotNull($this->memberRows(201)->sole()->deleted_at);
        $this->assertSame([], $this->leaders($g));
    }

    public function testARefusedRequestLeavesNoMemberRowBehind()
    {
        $athlete = $this->unlinkedAthlete();

        // A group that already has its leader: 409 leader_exists.
        $s = $this->session();
        $g = $this->group($s, [$this->leaderB]);
        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['athleteId' => $athlete]);
        $this->assertSame(409, $status);
        $this->assertSame('leader_exists', $body['error']);

        // A finished run: 409 session_past.
        $past = $this->group($this->pastSession());
        [$status, $body] = $this->api('POST', "/groups/{$past->id}/leaders", 'committee', ['athleteId' => $athlete]);
        $this->assertSame(409, $status);
        $this->assertSame('session_past', $body['error']);

        $this->assertSame(0, $this->memberRows($athlete)->count());
    }

    public function testACoLeaderCanBeAddedByAthleteToAGroupThatHasALeader()
    {
        $s = $this->session();
        $g = $this->group($s, [$this->leaderB]);
        $athlete = $this->unlinkedAthlete();

        [$status, $body] = $this->api('POST', "/groups/{$g->id}/leaders", 'committee', ['athleteId' => $athlete, 'role' => 'co_leader']);

        $this->assertSame(200, $status);
        $this->assertCount(2, $body['leaders']);
        $this->assertSame(1, $this->memberRows($athlete)->count());
    }

    public function testCommitteeRemovesALeaderAndTheGroupNeedsOneAgain()
    {
        $s = $this->session();
        // plain created it (so a self step-down would delete it); a committee removal must not.
        $g = $this->group($s, [$this->plain], ['created_by_member_id' => $this->plain->id]);
        $this->attend($s, $this->plain, 'going', $g);
        $before = $this->sessionUpdatedAt($s);
        $this->tick(60);

        [$status, $body] = $this->api('DELETE', "/groups/{$g->id}/leaders/{$this->plain->id}", 'committee');

        $this->assertSame(200, $status);
        $this->assertNull($body['deletedAt']);
        $this->assertSame('needs_leader', $body['status']);
        $this->assertSame([], $body['leaders']);
        $this->assertSame('withdrawn', SessionGroupLeader::where('group_id', $g->id)->first()->status);
        $this->assertNull(SessionAttendee::where('member_id', $this->plain->id)->first()->group_id);
        $this->assertNotNull(SessionGroup::find($g->id));
        $this->assertGreaterThan($before, $this->sessionUpdatedAt($s));
    }

    public function testOnlyCommitteeAndAdminMayRemoveSomeoneElse()
    {
        $s = $this->session();
        $g = $this->group($s, [$this->leaderB]);

        [$status] = $this->api('DELETE', "/groups/{$g->id}/leaders/{$this->leaderB->id}", 'plain');
        $this->assertSame(403, $status);

        [$status] = $this->api('DELETE', "/groups/{$g->id}/leaders/{$this->leaderB->id}", 'committee');
        $this->assertSame(200, $status);

        [$status] = $this->api('DELETE', "/groups/{$g->id}/leaders/{$this->leaderB->id}", 'admin'); // replay
        $this->assertSame(200, $status);

        [$status] = $this->api('DELETE', "/groups/{$g->id}/leaders/" . Str::uuid(), 'admin');
        $this->assertSame(404, $status);
    }

    public function testRemovingYourselfByIdIsTheSameAsLeadersMe()
    {
        $s = $this->session();
        $g = $this->group($s, [$this->leaderB]);

        [$status, $body] = $this->api('DELETE', "/groups/{$g->id}/leaders/{$this->leaderB->id}", 'leaderB');

        $this->assertSame(200, $status);
        $this->assertSame('needs_leader', $body['status']);
    }
}
