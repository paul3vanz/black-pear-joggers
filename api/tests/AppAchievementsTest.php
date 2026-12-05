<?php

require_once __DIR__ . '/AppGroupsBase.php';

use App\Models\Achievement;
use App\Models\ClubSession;
use App\Models\MemberAchievement;
use App\Models\Notification;
use App\Models\SessionCheckIn;
use App\Services\Achievements\AchievementSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * D143-D146: "Did you make it?", thanking leaders, achievements.
 * "Now" is Monday 2026-10-12 09:00 UTC (AppGroupsBase); the past run is 2026-10-05 19:00 London.
 */
class AppAchievementsTest extends AppGroupsBase
{
    private function checkIn(ClubSession $s, string $sub, bool $attended = true): array
    {
        return $this->api('PUT', "/sessions/{$s->id}/check-in", $sub, ['attended' => $attended]);
    }

    private function def(string $code): Achievement
    {
        return Achievement::where('club_id', 1)->where('code', $code)->firstOrFail();
    }

    private function claim(string $sub, array $codes, array $extra = []): array
    {
        return $this->api('POST', '/achievements/mine', $sub, $extra + [
            'id' => (string) Str::uuid(),
            'achievementIds' => array_map(fn ($c) => $this->def($c)->id, $codes),
        ]);
    }

    /** Past runs on consecutive days going back from 2026-10-11. */
    private function pastRuns(int $n): array
    {
        $runs = [];
        for ($i = 1; $i <= $n; $i++) {
            $runs[] = $this->session(['date' => Carbon::parse('2026-10-12')->subDays(($i - 1) % 6 + 1)->format('Y-m-d')]);
        }

        return $runs;
    }

    // ---- check-ins -------------------------------------------------------

    public function testCheckInWithoutSigningUpAndFirstRunBadge()
    {
        $s = $this->pastSession();

        [$status, $body] = $this->checkIn($s, 'plain');

        $this->assertSame(200, $status);
        $this->assertTrue($body['checkIn']['attended']);
        $this->assertSame('2026-10-05', $body['checkIn']['sessionDate']);
        $this->assertSame('member', $body['checkIn']['source']);
        $this->assertSame(['first_session'], array_column($body['awarded'], 'code'));
        $this->assertSame('app', $body['awarded'][0]['source']);
        $this->assertNull($body['awarded'][0]['celebratedAt']);
    }

    public function testSigningUpIsNotAttendance()
    {
        $s = $this->pastSession();
        $this->attend($s, $this->plain);

        [, $mine] = $this->api('GET', '/achievements/mine', 'plain');

        $this->assertSame([], $mine['items']);
        $this->assertSame(0, $mine['stats']['sessionsAttended']);
    }

    public function testOneRowPerMemberAndRunAndAnswersCanBeCorrected()
    {
        $s = $this->pastSession();

        $this->checkIn($s, 'plain', true);
        [, $body] = $this->checkIn($s, 'plain', false);
        $this->assertFalse($body['checkIn']['attended']);
        $this->assertSame([], $body['awarded']);
        [, $body] = $this->checkIn($s, 'plain', true);

        $this->assertSame(1, SessionCheckIn::where('session_id', $s->id)->count());
        // Already earned on the first yes: never twice.
        $this->assertSame([], $body['awarded']);
        $this->assertSame(1, MemberAchievement::where('member_id', $this->plain->id)->count());
    }

    public function testCheckInWindowAndCancelledRuns()
    {
        [$status, $body] = $this->checkIn($this->session(), 'plain'); // tonight
        $this->assertSame([409, 'not_started'], [$status, $body['error']]);

        [$status, $body] = $this->checkIn($this->session(['date' => '2026-09-28']), 'plain'); // 14 days ago
        $this->assertSame([409, 'check_in_closed'], [$status, $body['error']]);

        $cancelled = $this->pastSession();
        $cancelled->update(['status' => 'cancelled']);
        [$status, $body] = $this->checkIn($cancelled, 'plain');
        $this->assertSame([409, 'session_cancelled'], [$status, $body['error']]);

        [$status] = $this->api('PUT', '/sessions/' . Str::uuid() . '/check-in', 'plain', ['attended' => true]);
        $this->assertSame(404, $status);

        [$status, $body] = $this->api('PUT', "/sessions/{$this->pastSession()->id}/check-in", 'plain', []);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('attended', $body['errors']);
    }

    public function testCheckInRecordsGroupAndLeading()
    {
        $s = $this->pastSession();
        $g = $this->group($s, [$this->leaderA]);
        $this->attend($s, $this->plain, 'going', $g);

        [, $plain] = $this->checkIn($s, 'plain');
        [, $leader] = $this->checkIn($s, 'leaderA');

        $this->assertSame($g->id, $plain['checkIn']['groupId']);
        $this->assertFalse($plain['checkIn']['led']);
        $this->assertTrue($leader['checkIn']['led']);
        $this->assertEqualsCanonicalizing(['first_session', 'first_lead'], array_column($leader['awarded'], 'code'));
    }

    public function testCheckInOnARunThatDoesNotCountForAchievementsRecordsButEarnsNothing(): void
    {
        // Parkrun tourism, say: listed as a run but not a club event (D160).
        $s = $this->pastSession();
        $s->update(['counts_for_achievements' => false]);

        [, $body] = $this->checkIn($s, 'plain');

        $this->assertTrue($body['checkIn']['attended']);
        $this->assertSame([], $body['awarded']);

        [, $mine] = $this->api('GET', '/achievements/mine', 'plain');
        $this->assertSame([], $mine['items']);
        $this->assertSame(0, $mine['stats']['sessionsAttended']);

        // A later, ordinary run still earns the badge the excluded one didn't.
        [, $second] = $this->checkIn($this->pastSession(), 'plain');
        $this->assertSame(['first_session'], array_column($second['awarded'], 'code'));
    }

    public function testTenRunsMilestoneAndYearMilestone()
    {
        $runs = $this->pastRuns(10);

        $codes = [];
        foreach ($runs as $run) {
            [, $body] = $this->checkIn($run, 'plain');
            $codes = array_merge($codes, array_column($body['awarded'], 'code'));
        }

        $this->assertSame(['first_session', 'sessions_10', 'year_10'], $codes);

        [, $mine] = $this->api('GET', '/achievements/mine', 'plain');
        $year = collect($mine['items'])->firstWhere('code', 'year_10');
        $this->assertSame('2026', $year['period']);
        $this->assertSame(10, $mine['stats']['sessionsAttended']);
        $this->assertSame(10, $mine['stats']['sessionsThisYear']);
    }

    public function testCheckInsList()
    {
        $s = $this->pastSession();
        $this->checkIn($s, 'plain');

        [$status, $body] = $this->api('GET', '/check-ins', 'plain');
        $this->assertSame(200, $status);
        $this->assertSame([$s->id], array_column($body['items'], 'sessionId'));
        $this->assertNotNull($body['serverTime']);

        [, $other] = $this->api('GET', '/check-ins', 'coord');
        $this->assertSame([], $other['items']);

        $this->tick();
        [, $later] = $this->api('GET', '/check-ins?since=' . urlencode(Carbon::now()->toIso8601String()), 'plain');
        $this->assertSame([], $later['items']);
    }

    // ---- thanks ----------------------------------------------------------

    public function testThankingALeaderNotifiesThemPrivately()
    {
        $s = $this->pastSession();
        $this->group($s, [$this->leaderA]);

        [$status, $body] = $this->api('POST', "/sessions/{$s->id}/thanks", 'plain', ['leaderMemberId' => $this->leaderA->id]);
        $this->assertSame([409, 'not_checked_in'], [$status, $body['error']]);

        $this->checkIn($s, 'plain');
        [$status, $body] = $this->api('POST', "/sessions/{$s->id}/thanks", 'plain', [
            'leaderMemberId' => $this->leaderA->id, 'message' => 'Great pacing!',
        ]);
        $this->assertSame(201, $status);
        $this->assertSame('Great pacing!', $body['message']);

        // Again: updates the note, no second notification.
        [$status] = $this->api('POST', "/sessions/{$s->id}/thanks", 'plain', ['leaderMemberId' => $this->leaderA->id, 'message' => 'Thanks!']);
        $this->assertSame(200, $status);

        $notes = Notification::where('member_id', $this->leaderA->id)->where('category', 'thanks')->get();
        $this->assertCount(1, $notes);
        $this->assertSame('Pat L. says thanks for leading', $notes[0]->title);

        [, $received] = $this->api('GET', '/thanks', 'leaderA');
        $this->assertSame(1, $received['count']);
        $this->assertSame('Thanks!', $received['items'][0]['message']);
        $this->assertSame('Pat L.', $received['items'][0]['fromName']);

        // Nobody else sees the note; others see only the count.
        [, $theirs] = $this->api('GET', '/thanks', 'plain');
        $this->assertSame(0, $theirs['count']);
        [, $profile] = $this->api('GET', "/members/{$this->leaderA->id}/achievements", 'plain');
        $this->assertSame(1, $profile['stats']['thanksReceived']);

        [, $checkIns] = $this->api('GET', '/check-ins', 'plain');
        $this->assertSame([$this->leaderA->id], $checkIns['items'][0]['thankedLeaderIds']);
    }

    public function testOnlyLeadersOrTheCoordinatorCanBeThanked()
    {
        $s = $this->pastSession();
        $this->group($s, [$this->leaderA]);
        $this->checkIn($s, 'plain');
        $this->checkIn($s, 'leaderA');

        [$status, $body] = $this->api('POST', "/sessions/{$s->id}/thanks", 'plain', ['leaderMemberId' => $this->leaderB->id]);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('leaderMemberId', $body['errors']);

        [$status] = $this->api('POST', "/sessions/{$s->id}/thanks", 'leaderA', ['leaderMemberId' => $this->leaderA->id]);
        $this->assertSame(422, $status);

        [$status] = $this->api('POST', "/sessions/{$s->id}/thanks", 'plain', ['leaderMemberId' => $this->coord->id]);
        $this->assertSame(201, $status);
    }

    // ---- catalogue and claims --------------------------------------------

    public function testCatalogueIsSeededAndReseedIsANoOp()
    {
        [$status, $body] = $this->api('GET', '/achievements', 'plain');

        $this->assertSame(200, $status);
        $codes = array_column($body['items'], 'code');
        $this->assertContains('first_marathon', $codes);
        $this->assertContains('parkrun_tourist_25', $codes);
        $marathon = collect($body['items'])->firstWhere('code', 'first_marathon');
        $this->assertSame(['distance', 'road', '26.2', true, 'once'], [
            $marathon['category'], $marathon['badge'], $marathon['level'], $marathon['claimable'], $marathon['repeat'],
        ]);

        $this->assertSame(['inserted' => 0, 'updated' => 0], AchievementSeeder::seed(1));
    }

    public function testClaimingIsImmediateIdempotentAndCanCoverSeveral()
    {
        $id = (string) Str::uuid();
        $payload = [
            'id' => $id,
            'achievementIds' => [$this->def('first_marathon')->id, $this->def('first_overseas')->id],
            'eventName' => 'Berlin Marathon',
            'eventDate' => '2025-09-21',
            'finishTimeS' => 14400,
            'resultsUrl' => 'https://example.com/results',
            'notes' => 'Hot day',
        ];

        [$status, $body] = $this->api('POST', '/achievements/mine', 'plain', $payload);
        $this->assertSame(201, $status);
        $this->assertSame(['first_marathon', 'first_overseas'], array_column($body['items'], 'code'));
        $this->assertSame('member', $body['items'][0]['source']);
        $this->assertSame('Berlin Marathon', $body['items'][0]['eventName']);
        $this->assertSame('2025-09-21', $body['items'][0]['eventDate']);
        $this->assertSame(14400, $body['items'][0]['finishTimeS']);

        [$status, $again] = $this->api('POST', '/achievements/mine', 'plain', $payload);
        $this->assertSame(200, $status);
        $this->assertSame(array_column($body['items'], 'id'), array_column($again['items'], 'id'));

        // A second "first marathon" is not a new badge.
        [$status, $dup] = $this->claim('plain', ['first_marathon']);
        $this->assertSame(201, $status);
        $this->assertSame([], $dup['items']);
        $this->assertSame(['first_marathon'], $dup['already']);
        $this->assertSame(2, MemberAchievement::where('member_id', $this->plain->id)->count());
    }

    public function testMembersCannotClaimAutomaticBadges()
    {
        [$status, $body] = $this->claim('plain', ['sessions_100']);

        $this->assertSame(422, $status);
        $this->assertArrayHasKey('achievementIds', $body['errors']);
        $this->assertSame(0, MemberAchievement::count());

        $first = $this->def('first_5k');
        $first->update(['active' => false]);
        [$status] = $this->claim('plain', ['first_5k']);
        $this->assertSame(422, $status);
    }

    public function testClaimValidation()
    {
        $cases = [
            [['achievementIds' => []], 'achievementIds'],
            [['resultsUrl' => 'javascript:alert(1)'], 'resultsUrl'],
            [['eventDate' => '2027-01-01'], 'eventDate'],
            [['finishTimeS' => 0], 'finishTimeS'],
            [['notes' => str_repeat('x', 1001)], 'notes'],
        ];

        foreach ($cases as [$extra, $field]) {
            [$status, $body] = $this->claim('plain', ['first_5k'], $extra);
            $this->assertSame(422, $status, $field);
            $this->assertArrayHasKey($field, $body['errors'], $field);
        }

        // New parkrun needs the event name.
        [$status, $body] = $this->claim('plain', ['parkrun_new']);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('eventName', $body['errors']);
    }

    public function testDistinctParkrunsUnlockTheTouristBadge()
    {
        $names = ['Worcester', 'Kidderminster', 'Malvern', 'Cannon Hill', 'Brueton'];

        foreach ($names as $i => $name) {
            [, $body] = $this->claim('plain', ['parkrun_new'], ['eventName' => "$name parkrun"]);
            $codes = array_column($body['items'], 'code');
            $this->assertSame($i === 4 ? ['parkrun_new', 'parkrun_tourist_5'] : ['parkrun_new'], $codes, $name);
        }

        // The same place twice (any spacing or case) is not new.
        [, $body] = $this->claim('plain', ['parkrun_new'], ['eventName' => '  worcester   PARKRUN ']);
        $this->assertSame([], $body['items']);
        $this->assertSame(['parkrun_new'], $body['already']);
    }

    public function testRepeatableClaimsAndWithdrawing()
    {
        [, $a] = $this->claim('plain', ['pb'], ['eventName' => 'Worcester 10K', 'finishTimeS' => 2900]);
        [, $b] = $this->claim('plain', ['pb'], ['eventName' => 'Worcester 10K', 'finishTimeS' => 2850]);
        $this->assertCount(1, $a['items']);
        $this->assertCount(1, $b['items']);

        [, $first] = $this->claim('plain', ['first_10k']);
        $rowId = $first['items'][0]['id'];

        [$status] = $this->api('DELETE', "/achievements/mine/$rowId", 'coord');
        $this->assertSame(404, $status);

        [$status] = $this->api('DELETE', "/achievements/mine/$rowId", 'plain');
        $this->assertSame(204, $status);
        [$status] = $this->api('DELETE', "/achievements/mine/$rowId", 'plain');
        $this->assertSame(204, $status);

        // It can be claimed again, and the tombstone syncs.
        [, $again] = $this->claim('plain', ['first_10k']);
        $this->assertCount(1, $again['items']);
        [, $mine] = $this->api('GET', '/achievements/mine?since=2026-01-01T00:00:00Z', 'plain');
        $gone = collect($mine['items'])->firstWhere('id', $rowId);
        $this->assertNotNull($gone['deletedAt']);

        // App-awarded badges stay.
        [, $checked] = $this->checkIn($this->pastSession(), 'plain');
        [$status, $body] = $this->api('DELETE', "/achievements/mine/{$checked['awarded'][0]['id']}", 'plain');
        $this->assertSame([403, 'awarded_by_app'], [$status, $body['error']]);
    }

    public function testCelebratedIsRecordedOnce()
    {
        [, $body] = $this->checkIn($this->pastSession(), 'plain');
        $id = $body['awarded'][0]['id'];

        [$status] = $this->api('POST', '/achievements/mine/celebrated', 'plain', ['ids' => [$id]]);
        $this->assertSame(204, $status);

        [, $mine] = $this->api('GET', '/achievements/mine', 'plain');
        $this->assertNotNull($mine['items'][0]['celebratedAt']);

        // Someone else's ids are ignored.
        [, $theirs] = $this->checkIn($this->pastSession(), 'coord');
        $this->api('POST', '/achievements/mine/celebrated', 'plain', ['ids' => [$theirs['awarded'][0]['id']]]);
        $this->assertNull(MemberAchievement::find($theirs['awarded'][0]['id'])->celebrated_at);
    }

    public function testAnotherMembersCollectionHidesPrivateFields()
    {
        $this->claim('plain', ['first_half'], ['eventName' => 'Worcester Half', 'finishTimeS' => 6300, 'notes' => 'private']);

        [$status, $body] = $this->api('GET', "/members/{$this->plain->id}/achievements", 'coord');

        $this->assertSame(200, $status);
        $this->assertSame('Worcester Half', $body['items'][0]['eventName']);
        $this->assertSame(6300, $body['items'][0]['finishTimeS']);
        $this->assertArrayNotHasKey('notes', $body['items'][0]);
        $this->assertArrayNotHasKey('celebratedAt', $body['items'][0]);

        [$status] = $this->api('GET', '/members/' . Str::uuid() . '/achievements', 'coord');
        $this->assertSame(404, $status);
    }
}
