<?php

require_once __DIR__ . '/AppGroupsBase.php';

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
