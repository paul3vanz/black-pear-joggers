<?php

require_once __DIR__ . '/AppProfilesBase.php';

use App\Models\Achievement;
use App\Models\ClubMember;
use App\Models\ClubSession;
use App\Models\ContentReport;
use App\Models\Device;
use App\Models\GroupMessage;
use App\Models\GroupThreadState;
use App\Models\LeaderMessage;
use App\Models\LeaderThanks;
use App\Models\LeaderThreadMember;
use App\Models\LeaderThreadState;
use App\Models\MemberAchievement;
use App\Models\MemberBlock;
use App\Models\MemberPreference;
use App\Models\MemberSeriesPref;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\Post;
use App\Models\PostComment;
use App\Models\PostReceipt;
use App\Models\PostThreadState;
use App\Models\SessionCheckIn;
use App\Models\SessionGroup;
use App\Models\SessionSeries;
use App\Services\TestDataCleardown;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * App\Services\TestDataCleardown: the pre-launch wipe of groups, attendance,
 * chat/thread history, updates, notifications, achievements and safety
 * reports, while accounts, roles, member preferences, profiles and the
 * runs/series themselves are kept.
 *
 * !! If you add a table to TestDataCleardown::TABLES, add it to populate()
 * !! below too, or testClearsEveryListedTableAcrossAllClubs will not catch a
 * !! table that was never actually populated (and so never really tested).
 */
class AppCleardownTestDataTest extends AppProfilesBase
{
    private SessionSeries $series;

    protected function setUp(): void
    {
        parent::setUp();

        $this->series = SessionSeries::create([
            'club_id' => 1, 'title' => 'Monday club run', 'weekday' => 1, 'start_time' => '19:00',
            'duration_min' => 90, 'interval_weeks' => 1, 'valid_from' => '2026-01-01', 'group_mode' => 'paced',
        ]);
    }

    private function rowsFor(string $table, ?int $clubId = null): int
    {
        $query = DB::table($table);
        if ($clubId !== null) {
            $query->where('club_id', $clubId);
        }

        return $query->count();
    }

    /** Fills every table TestDataCleardown clears, plus every table it must leave alone, for one club. */
    private function populate(int $clubId, ClubMember $a, ClubMember $b, ClubSession $session, SessionGroup $group): void
    {
        MemberPreference::create(['club_id' => $clubId, 'member_id' => $a->id]);
        NotificationPreference::create(['club_id' => $clubId, 'member_id' => $a->id, 'category' => 'club_updates', 'push_enabled' => false]);
        $this->seedProfile($a, ['bio' => 'About me'], true);
        Device::create(['user_id' => "user-$clubId-a", 'token' => "tok-$clubId-a", 'platform' => 'android']);

        MemberSeriesPref::create(['club_id' => $clubId, 'member_id' => $a->id, 'series_id' => $this->series->id, 'reminders' => true]);

        GroupMessage::create(['club_id' => $clubId, 'group_id' => $group->id, 'member_id' => $a->id, 'body' => 'hi']);
        GroupThreadState::create(['club_id' => $clubId, 'group_id' => $group->id, 'member_id' => $a->id, 'muted' => true]);

        LeaderMessage::create(['club_id' => $clubId, 'session_id' => $session->id, 'member_id' => $a->id, 'body' => 'asking']);
        LeaderThreadState::create(['club_id' => $clubId, 'session_id' => $session->id, 'member_id' => $a->id, 'muted' => true]);
        LeaderThreadMember::create(['club_id' => $clubId, 'session_id' => $session->id, 'member_id' => $a->id]);

        $post = Post::create(['club_id' => $clubId, 'author_member_id' => $a->id, 'title' => 'News', 'body_md' => 'x', 'published_at' => Carbon::now()]);
        PostComment::create(['club_id' => $clubId, 'post_id' => $post->id, 'member_id' => $a->id, 'body' => 'a question']);
        PostThreadState::create(['club_id' => $clubId, 'post_id' => $post->id, 'member_id' => $a->id, 'muted' => true]);
        PostReceipt::create(['club_id' => $clubId, 'post_id' => $post->id, 'member_id' => $a->id, 'delivered_at' => Carbon::now()]);

        Notification::create(['club_id' => $clubId, 'member_id' => $a->id, 'category' => 'club_updates', 'title' => 't', 'body' => 'b']);

        $achievement = Achievement::firstOrCreate(
            ['club_id' => $clubId, 'code' => 'first_session'],
            ['name' => 'First', 'description' => 'd', 'category' => 'participation', 'badge' => 'shoe', 'rule' => 'attended_sessions']
        );
        MemberAchievement::create([
            'club_id' => $clubId, 'member_id' => $a->id, 'achievement_id' => $achievement->id,
            'award_key' => 'once', 'source' => 'app', 'earned_at' => Carbon::now(),
        ]);
        SessionCheckIn::create(['club_id' => $clubId, 'session_id' => $session->id, 'member_id' => $a->id, 'session_date' => '2026-10-12', 'attended' => true]);
        LeaderThanks::create(['club_id' => $clubId, 'session_id' => $session->id, 'from_member_id' => $a->id, 'leader_member_id' => $b->id]);

        MemberBlock::create(['club_id' => $clubId, 'blocker_member_id' => $a->id, 'blocked_member_id' => $b->id]);
        ContentReport::create(['club_id' => $clubId, 'reporter_member_id' => $a->id, 'reported_member_id' => $b->id, 'kind' => 'profile', 'reason' => 'spam']);

        $this->attend($session, $a, 'going', $group);
    }

    public function testDryRunCountsEverythingWithoutDeleting()
    {
        $session = $this->session();
        $group = $this->group($session, [$this->leaderB]);
        $this->populate(1, $this->plain, $this->leaderB, $session, $group);

        $counts = (new TestDataCleardown())->counts();

        foreach (TestDataCleardown::TABLES as $table) {
            $this->assertGreaterThan(0, $counts[$table], "populate() does not fill $table: extend it so this is really tested");
        }

        // A dry run is read-only.
        foreach (TestDataCleardown::TABLES as $table) {
            $this->assertGreaterThan(0, $this->rowsFor($table), $table);
        }
    }

    public function testClearsEveryListedTableAcrossAllClubs()
    {
        $this->otherClub();
        $session1 = $this->session();
        $group1 = $this->group($session1, [$this->leaderB]);
        $this->populate(1, $this->plain, $this->leaderB, $session1, $group1);

        $member2a = ClubMember::create(['club_id' => 2, 'athlete_id' => 501, 'display_name' => 'Other A']);
        $member2b = ClubMember::create(['club_id' => 2, 'athlete_id' => 502, 'display_name' => 'Other B']);
        $session2 = ClubSession::create([
            'club_id' => 2, 'title' => 'Other run', 'group_mode' => 'paced',
        ] + \App\Services\SessionGenerator::times('2026-10-12', '19:00', 90, 'Europe/London'));
        $group2 = SessionGroup::create(['club_id' => 2, 'session_id' => $session2->id, 'status' => 'needs_leader']);
        $this->populate(2, $member2a, $member2b, $session2, $group2);

        $deleted = (new TestDataCleardown())->run();

        foreach (TestDataCleardown::TABLES as $table) {
            $this->assertGreaterThan(0, $deleted[$table], "$table: nothing was reported deleted");
            $this->assertSame(0, $this->rowsFor($table), "$table still has rows after a full run");
        }
    }

    public function testKeepsAccountsRolesPreferencesProfilesAndTheRunsThemselves()
    {
        $session = $this->session();
        $group = $this->group($session, [$this->leaderB]);
        $this->populate(1, $this->plain, $this->leaderB, $session, $group);

        (new TestDataCleardown())->run();

        $this->assertSame(1, ClubMember::where('id', $this->plain->id)->count());
        $this->assertSame(['admin'], ClubMember::find($this->admin->id)->roles, 'roles are untouched');
        $this->assertSame(1, $this->rowsFor('member_logins'));
        $this->assertSame(1, MemberPreference::where('member_id', $this->plain->id)->count());
        $this->assertSame(1, NotificationPreference::where('member_id', $this->plain->id)->count());
        $this->assertSame(1, $this->rowsFor('member_profiles'));
        $this->assertSame(1, $this->rowsFor('member_photos'));
        $this->assertSame(1, $this->rowsFor('devices'));
        $this->assertSame(1, SessionSeries::where('id', $this->series->id)->count());
        $this->assertSame(1, ClubSession::where('id', $session->id)->count());
        $this->assertSame(1, Achievement::where('club_id', 1)->where('code', 'first_session')->count(), 'the badge catalogue is kept, only what was earned goes');
    }

    public function testScopedToOneClubLeavesTheOtherClubAlone()
    {
        $this->otherClub();
        $session1 = $this->session();
        $group1 = $this->group($session1, [$this->leaderB]);
        $this->populate(1, $this->plain, $this->leaderB, $session1, $group1);

        $member2a = ClubMember::create(['club_id' => 2, 'athlete_id' => 501, 'display_name' => 'Other A']);
        $member2b = ClubMember::create(['club_id' => 2, 'athlete_id' => 502, 'display_name' => 'Other B']);
        $session2 = ClubSession::create([
            'club_id' => 2, 'title' => 'Other run', 'group_mode' => 'paced',
        ] + \App\Services\SessionGenerator::times('2026-10-12', '19:00', 90, 'Europe/London'));
        $group2 = SessionGroup::create(['club_id' => 2, 'session_id' => $session2->id, 'status' => 'needs_leader']);
        $this->populate(2, $member2a, $member2b, $session2, $group2);

        (new TestDataCleardown())->run(1);

        foreach (TestDataCleardown::TABLES as $table) {
            $this->assertSame(0, $this->rowsFor($table, 1), "$table: club 1 should be cleared");
            $this->assertGreaterThan(0, $this->rowsFor($table, 2), "$table: club 2 should be untouched");
        }
    }

    public function testEveryListedTableReallyExistsInTheSchema()
    {
        $known = array_map(fn ($row) => $row->name, DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"));

        foreach (TestDataCleardown::TABLES as $table) {
            $this->assertContains($table, $known, "TestDataCleardown::TABLES names a table that does not exist: $table");
        }
    }
}
