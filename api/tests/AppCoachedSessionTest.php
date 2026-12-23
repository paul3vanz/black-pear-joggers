<?php

require_once __DIR__ . '/AppGroupsBase.php';

use App\Models\ClubSession;
use App\Models\Notification;
use App\Models\SessionSeries;
use App\Services\RunReminderService;
use App\Services\SessionGenerator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

/**
 * D162: a series has its own coordinator, copied onto the runs it generates, and a coached
 * (`single`) session whose coordinator is its coach is never "waiting for a leader".
 */
class AppCoachedSessionTest extends AppGroupsBase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    private function seriesBody(array $extra = []): array
    {
        return $extra + [
            'title' => 'Track night', 'weekday' => 3, 'startTime' => '19:00', 'groupMode' => 'single',
            'validFrom' => '2026-10-12',
        ];
    }

    private function occurrences(string $seriesId): array
    {
        return ClubSession::where('series_id', $seriesId)->orderBy('occurrence_date')->get()->all();
    }

    // ---- series coordinator ------------------------------------------------------------------

    public function testASeriesCoordinatorIsStoredPresentedAndCopiedOntoItsRuns()
    {
        [$status, $series] = $this->api('POST', '/series', 'committee', $this->seriesBody(['coordinatorMemberId' => $this->leaderA->id]));

        $this->assertSame(201, $status);
        $this->assertSame($this->leaderA->id, $series['coordinatorMemberId']);
        $this->assertSame($this->leaderA->display_name, $series['coordinatorName']);

        $runs = $this->occurrences($series['id']);
        $this->assertNotEmpty($runs);

        foreach ($runs as $run) {
            $this->assertSame($this->leaderA->id, $run->coordinator_member_id);
        }

        [, $list] = $this->api('GET', '/series', 'plain');
        $this->assertSame($this->leaderA->id, $list['items'][0]['coordinatorMemberId']);
    }

    public function testASeriesWithoutACoordinatorHasNone()
    {
        [, $series] = $this->api('POST', '/series', 'committee', $this->seriesBody());

        $this->assertNull($series['coordinatorMemberId']);
        $this->assertNull($series['coordinatorName']);
        $this->assertNull($this->occurrences($series['id'])[0]->coordinator_member_id);
    }

    public function testACoordinatorMustBeAMemberOfTheClub()
    {
        [$status, $body] = $this->api('POST', '/series', 'committee', $this->seriesBody([
            'coordinatorMemberId' => '00000000-0000-4000-8000-000000000000',
        ]));
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('coordinatorMemberId', $body['errors']);

        [, $series] = $this->api('POST', '/series', 'committee', $this->seriesBody());
        [$status] = $this->api('PATCH', "/series/{$series['id']}", 'committee', ['coordinatorMemberId' => 'not-a-uuid']);
        $this->assertSame(422, $status);
    }

    public function testChangingTheSeriesCoordinatorMovesRunsStillOnTheOldOneButNotOnesWithTheirOwn()
    {
        [, $series] = $this->api('POST', '/series', 'committee', $this->seriesBody(['coordinatorMemberId' => $this->leaderA->id]));
        $runs = $this->occurrences($series['id']);

        // One occurrence is given its own coordinator by hand (no detach: coordinators never detach).
        [$status] = $this->api('PATCH', "/sessions/{$runs[1]->id}", 'committee', ['coordinatorMemberId' => $this->coord->id]);
        $this->assertSame(200, $status);

        [$status, $updated] = $this->api('PATCH', "/series/{$series['id']}", 'committee', ['coordinatorMemberId' => $this->leaderB->id]);
        $this->assertSame(200, $status);
        $this->assertSame($this->leaderB->id, $updated['coordinatorMemberId']);

        $after = $this->occurrences($series['id']);
        $this->assertSame($this->leaderB->id, $after[0]->coordinator_member_id);
        $this->assertSame($this->coord->id, $after[1]->coordinator_member_id);
        $this->assertSame($this->leaderB->id, $after[2]->coordinator_member_id);
    }

    public function testSettingACoordinatorOnAnExistingSeriesFillsRunsThatHadNone()
    {
        [, $series] = $this->api('POST', '/series', 'committee', $this->seriesBody());
        $this->assertNull($this->occurrences($series['id'])[0]->coordinator_member_id);

        $this->api('PATCH', "/series/{$series['id']}", 'committee', ['coordinatorMemberId' => $this->leaderA->id]);

        foreach ($this->occurrences($series['id']) as $run) {
            $this->assertSame($this->leaderA->id, $run->coordinator_member_id);
        }

        // ...and clearing it again empties them.
        $this->api('PATCH', "/series/{$series['id']}", 'committee', ['coordinatorMemberId' => null]);

        foreach ($this->occurrences($series['id']) as $run) {
            $this->assertNull($run->coordinator_member_id);
        }
    }

    public function testAnUnrelatedSeriesEditLeavesRunCoordinatorsAlone()
    {
        [, $series] = $this->api('POST', '/series', 'committee', $this->seriesBody(['coordinatorMemberId' => $this->leaderA->id]));
        $runs = $this->occurrences($series['id']);
        $this->api('PATCH', "/sessions/{$runs[0]->id}", 'committee', ['coordinatorMemberId' => $this->coord->id]);

        $this->api('PATCH', "/series/{$series['id']}", 'committee', ['title' => 'Track night (new)']);

        $this->assertSame($this->coord->id, $this->occurrences($series['id'])[0]->coordinator_member_id);
    }

    public function testOnlyTheCommitteeCanSetASeriesCoordinator()
    {
        [, $series] = $this->api('POST', '/series', 'committee', $this->seriesBody());

        [$status] = $this->api('PATCH', "/series/{$series['id']}", 'leaderB', ['coordinatorMemberId' => $this->leaderB->id]);
        $this->assertSame(403, $status);
    }

    // ---- a coached session with its coach is not waiting for a leader -----------------------

    private function runAt(string $utc): array
    {
        Carbon::setTestNow($now = Carbon::parse($utc, 'UTC'));

        return app(RunReminderService::class)->run($now);
    }

    public function testACoachedSessionWithItsCoachAsksNobodyToLead()
    {
        $s = $this->session(['group_mode' => 'single', 'coordinator_member_id' => $this->coord->id]);
        $this->attend($s, $this->plain, 'going');

        $this->assertTrue($s->hasCoach());
        $this->assertFalse($s->expectsLeaders());
        $this->assertSame(0, $this->runAt('2026-10-12 09:00')['leadersNeeded']);
        $this->assertSame(0, Notification::where('category', 'leaders_needed')->count());
    }

    public function testACoachedSessionWithNoCoachStillAsksForLeaders()
    {
        $s = $this->session(['group_mode' => 'single', 'coordinator_member_id' => null]);
        $this->attend($s, $this->plain, 'going');

        $this->assertFalse($s->hasCoach());
        $this->assertTrue($s->expectsLeaders());
        $this->assertSame(1, $this->runAt('2026-10-12 09:00')['leadersNeeded']);
    }

    public function testACoordinatorOnAPacedRunDoesNotStandInForLeaders()
    {
        $s = $this->session(['group_mode' => 'paced', 'coordinator_member_id' => $this->coord->id]);
        $this->attend($s, $this->plain, 'going');

        $this->assertFalse($s->hasCoach());
        $this->assertTrue($s->expectsLeaders());
        $this->assertSame(1, $this->runAt('2026-10-12 09:00')['leadersNeeded']);
    }

    public function testAGroupOnACoachedSessionIsNotMarkedAsNeedingALeader()
    {
        $s = $this->session(['group_mode' => 'single', 'coordinator_member_id' => $this->coord->id]);

        [$status, $group] = $this->api('POST', "/sessions/{$s->id}/groups", 'coord', ['lead' => false, 'label' => 'Track group']);

        $this->assertSame(201, $status);
        $this->assertSame('active', $group['status']);
    }

    public function testTheLastLeaderStepdownOnACoachedSessionAsksNobodyElse()
    {
        $s = $this->session(['group_mode' => 'single', 'coordinator_member_id' => $this->coord->id]);
        $g = $this->group($s, [$this->leaderA]);
        $this->attend($s, $this->plain, 'going', $g);

        [$status] = $this->api('DELETE', "/groups/{$g->id}/leaders/me", 'leaderA');

        $this->assertSame(200, $status);
        $this->assertSame(0, Notification::where('category', 'leaders_needed')->count());
        $this->assertSame(0, Notification::where('dedupe_key', 'leader_withdrawn:' . $g->id)->count());
    }
}
