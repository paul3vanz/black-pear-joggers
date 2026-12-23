<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A series' own coordinator (D162): the person who runs, or for a coached
 * session coaches, every occurrence. SessionGenerator copies it onto the runs
 * it creates; a run's own coordinator can still be changed afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('session_series', function (Blueprint $table) {
            $table->uuid('coordinator_member_id')->nullable();
            $table->foreign('coordinator_member_id')->references('id')->on('club_members');
        });
    }

    public function down(): void
    {
        Schema::table('session_series', function (Blueprint $table) {
            $table->dropForeign(['coordinator_member_id']);
            $table->dropColumn('coordinator_member_id');
        });
    }
};
