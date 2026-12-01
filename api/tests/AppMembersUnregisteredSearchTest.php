<?php

require_once __DIR__ . '/AppGroupsBase.php';

use Illuminate\Support\Facades\DB;

/**
 * GET /members?unregistered=1: current members with no club_members row yet, for the committee to
 * name as a leader by athleteId. Opt-in, name search only, never urn or date of birth.
 */
class AppMembersUnregisteredSearchTest extends AppGroupsBase
{
    private function athlete(int $id, string $first, string $last, bool $active = true): void
    {
        $this->makeAthlete(['id' => $id, 'urn' => 2000000 + $id, 'athlete_id' => $id, 'po10_guid' => null, 'first_name' => $first, 'last_name' => $last]);

        if ($active) {
            $this->registerAthlete(2000000 + $id);
        }
    }

    private function search(string $query, string $sub = 'committee'): array
    {
        return $this->api('GET', '/members?' . $query, $sub);
    }

    public function testNotIncludedUnlessAsked()
    {
        $this->athlete(301, 'Sam', 'Bee');

        [$status, $body] = $this->search('q=Sam');

        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('unregistered', $body);
    }

    public function testFindsCurrentMembersWithNoMemberRowByWords()
    {
        $this->athlete(301, 'Sam', 'Bee');
        $this->athlete(302, 'Samantha', 'Ray');
        $this->athlete(303, 'Tom', 'Bee');

        [, $body] = $this->search('q=' . urlencode('sam bee') . '&unregistered=1');

        $this->assertSame([['athleteId' => 301, 'displayName' => 'Sam Bee', 'status' => 'active']], $body['unregistered']);

        [, $body] = $this->search('q=Bee&unregistered=true');

        $this->assertSame([301, 303], array_column($body['unregistered'], 'athleteId'));
    }

    public function testLeavesOutPeopleWhoAreAlreadyMembers()
    {
        $this->athlete(301, 'Sam', 'Bee');
        // plain (athlete 201, "Pat Last201") is a member already, even if they deleted their account.
        $this->plain->delete();
        DB::table('athletes')->where('id', 201)->update(['first_name' => 'Sam']);

        [, $body] = $this->search('q=Sam&unregistered=1');

        $this->assertSame([301], array_column($body['unregistered'], 'athleteId'));
    }

    public function testListsLapsedAthletesTooAfterTheCurrentOnes()
    {
        // "Active" is only an approximation, so someone who looks lapsed must still be findable.
        $this->athlete(302, 'Sam', 'Adams', false);
        $this->athlete(301, 'Sam', 'Bee');
        $this->athlete(303, 'Sam', 'Cole', false);

        [, $body] = $this->search('q=Sam&unregistered=1');

        $this->assertSame([301, 302, 303], array_column($body['unregistered'], 'athleteId'));
        $this->assertSame(['active', 'lapsed', 'lapsed'], array_column($body['unregistered'], 'status'));
    }

    public function testNeedsAtLeastTwoCharactersAndCapsTheList()
    {
        for ($i = 0; $i < 30; $i++) {
            $this->athlete(400 + $i, 'Sam', 'Runner' . $i);
        }

        [, $body] = $this->search('q=S&unregistered=1');
        $this->assertSame([], $body['unregistered']);

        [, $body] = $this->search('unregistered=1');
        $this->assertSame([], $body['unregistered']);

        [, $body] = $this->search('q=Sam&unregistered=1');
        $this->assertCount(20, $body['unregistered']);
    }

    public function testNeverReturnsUrnOrDateOfBirth()
    {
        $this->athlete(301, 'Sam', 'Bee');

        [, $body] = $this->search('q=Sam&unregistered=1');

        $this->assertSame(['athleteId', 'displayName', 'status'], array_keys($body['unregistered'][0]));
    }

    public function testOnlyCommitteeAndAdminAndAdminOnlyValuesAreChecked()
    {
        $this->athlete(301, 'Sam', 'Bee');

        [$status] = $this->search('q=Sam&unregistered=1', 'plain');
        $this->assertSame(403, $status);

        [$status, $body] = $this->search('q=Sam&unregistered=1', 'admin');
        $this->assertSame(200, $status);
        $this->assertCount(1, $body['unregistered']);

        [$status] = $this->search('q=Sam&unregistered=maybe');
        $this->assertSame(422, $status);
    }
}
