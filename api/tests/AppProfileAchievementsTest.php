<?php

require_once __DIR__ . '/AppProfilesBase.php';

use App\Models\Achievement;
use App\Models\MemberAchievement;

/**
 * D155: achievements for setting a profile photo and writing a bio of at least 40 characters.
 */
class AppProfileAchievementsTest extends AppProfilesBase
{
    private function def(string $code): Achievement
    {
        return Achievement::where('club_id', 1)->where('code', $code)->firstOrFail();
    }

    private function hasAward(string $sub, string $code): bool
    {
        $member = $this->{$sub};

        return MemberAchievement::where('member_id', $member->id)->where('achievement_id', $this->def($code)->id)->exists();
    }

    public function testUploadingAPhotoEarnsItOnceNotTwice()
    {
        $this->upload('plain', $this->jpeg());
        $this->assertTrue($this->hasAward('plain', 'profile_photo'));

        $this->assertSame(1, MemberAchievement::where('member_id', $this->plain->id)->count());
        $this->upload('plain', $this->jpeg(256, 256, 20)); // replacing the photo does not earn it again
        $this->assertSame(1, MemberAchievement::where('member_id', $this->plain->id)->count());
    }

    public function testDeletingThenReUploadingDoesNotEarnItTwice()
    {
        $this->upload('plain', $this->jpeg());
        $this->api('DELETE', '/member-profile/photo', 'plain');
        $this->upload('plain', $this->jpeg());

        $this->assertSame(1, MemberAchievement::where('member_id', $this->plain->id)->count());
    }

    public function testABioUnder40CharactersDoesNotEarnItButReachingItDoes()
    {
        $this->api('PUT', '/member-profile', 'plain', ['bio' => str_repeat('a', 39)]);
        $this->assertFalse($this->hasAward('plain', 'profile_bio'));

        $this->api('PUT', '/member-profile', 'plain', ['bio' => str_repeat('a', 40)]);
        $this->assertTrue($this->hasAward('plain', 'profile_bio'));
    }

    public function testClearingTheBioDoesNotTakeTheAwardBack()
    {
        $this->api('PUT', '/member-profile', 'plain', ['bio' => str_repeat('a', 40)]);
        $this->api('PUT', '/member-profile', 'plain', ['bio' => null]);

        $this->assertTrue($this->hasAward('plain', 'profile_bio'));
    }

    public function testSavingGoalsAloneDoesNotCheckTheBioRule()
    {
        $this->api('PUT', '/member-profile', 'plain', ['goals' => str_repeat('a', 40)]);

        $this->assertFalse($this->hasAward('plain', 'profile_bio'));
        $this->assertSame(0, MemberAchievement::count());
    }

    public function testBothBadgesShowUpInMyAchievements()
    {
        $this->upload('plain', $this->jpeg());
        $this->api('PUT', '/member-profile', 'plain', ['bio' => str_repeat('a', 40)]);

        [, $mine] = $this->api('GET', '/achievements/mine', 'plain');
        $codes = array_column($mine['items'], 'code');
        $this->assertEqualsCanonicalizing(['profile_photo', 'profile_bio'], $codes);
    }
}
