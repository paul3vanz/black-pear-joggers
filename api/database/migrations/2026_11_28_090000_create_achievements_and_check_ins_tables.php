<?php

use App\Services\Achievements\AchievementSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Achievements, "Did you make it?" and thanking leaders (D143-D146).
 *
 *  - session_check_ins: a member saying whether they made it to a run, after it started.
 *    Separate from session_attendees (the RSVP, an intention): signing up never counts.
 *    One row per member and run; `attended` false is kept so the prompt stops asking.
 *  - leader_thanks: one member thanking one leader for one run, with an optional private note.
 *  - achievements: the club's catalogue (definitions). Seeded from AchievementCatalogue.
 *  - member_achievements: what a member has earned. `award_key` makes awards idempotent:
 *    'once', a year ('2026'), a hash of an event name, or the row id for repeatable claims;
 *    unique(member_id, achievement_id, award_key). A withdrawn claim is soft-deleted and its
 *    key rewritten ('x:<id>') so the same claim can be made again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_check_ins', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->unsignedInteger('club_id');
            $table->uuid('session_id');
            $table->uuid('member_id');
            $table->uuid('group_id')->nullable(); // their group when they answered (RSVP or the group they led)
            $table->date('session_date');         // club-local date of the run
            $table->boolean('attended');
            $table->boolean('led')->default(false); // a confirmed leader of a live group of the run when they answered
            $table->string('source', 20)->default('member');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->foreign('club_id')->references('id')->on('clubs');
            $table->foreign('session_id')->references('id')->on('sessions');
            $table->foreign('member_id')->references('id')->on('club_members');
            $table->unique(['session_id', 'member_id']);
            $table->index(['member_id', 'updated_at']);
            $table->index(['member_id', 'session_date']);
        });

        Schema::create('leader_thanks', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->unsignedInteger('club_id');
            $table->uuid('session_id');
            $table->uuid('from_member_id');
            $table->uuid('leader_member_id');
            $table->string('message', 500)->nullable();
            $table->timestamps();

            $table->foreign('club_id')->references('id')->on('clubs');
            $table->foreign('session_id')->references('id')->on('sessions');
            $table->foreign('from_member_id')->references('id')->on('club_members');
            $table->foreign('leader_member_id')->references('id')->on('club_members');
            $table->unique(['session_id', 'from_member_id', 'leader_member_id']);
            $table->index(['leader_member_id', 'created_at']);
        });

        Schema::create('achievements', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->unsignedInteger('club_id');
            $table->string('code', 64);
            $table->string('name', 80);
            $table->string('description', 255);
            $table->string('category', 20);
            $table->string('badge', 40);
            $table->string('level', 12)->nullable();
            $table->string('rule', 30);
            $table->json('params')->nullable();
            $table->boolean('claimable')->default(false);
            $table->string('repeats', 12)->default('once');
            $table->json('requires')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('club_id')->references('id')->on('clubs');
            $table->unique(['club_id', 'code']);
        });

        Schema::create('member_achievements', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->unsignedInteger('club_id');
            $table->uuid('member_id');
            $table->uuid('achievement_id');
            $table->string('award_key', 64);
            $table->uuid('submission_id')->nullable(); // the client id of the claim that made it
            $table->string('source', 10);              // app | member
            // An explicit default: without one, MariaDB < 10.10 / MySQL with explicit_defaults_for_timestamp
            // off would add ON UPDATE CURRENT_TIMESTAMP and reset it whenever the row changes.
            $table->timestamp('earned_at')->useCurrent();
            $table->string('event_name', 150)->nullable();
            $table->date('event_date')->nullable();
            $table->unsignedInteger('finish_time_s')->nullable();
            $table->string('results_url', 500)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->timestamp('celebrated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('club_id')->references('id')->on('clubs');
            $table->foreign('member_id')->references('id')->on('club_members');
            $table->foreign('achievement_id')->references('id')->on('achievements');
            $table->unique(['member_id', 'achievement_id', 'award_key']);
            $table->index(['member_id', 'updated_at']);
            $table->index('submission_id');
        });

        foreach (DB::table('clubs')->pluck('id') as $clubId) {
            AchievementSeeder::seed((int) $clubId);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('member_achievements');
        Schema::dropIfExists('achievements');
        Schema::dropIfExists('leader_thanks');
        Schema::dropIfExists('session_check_ins');
    }
};
