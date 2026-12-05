<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether checking into a run (and its series) counts towards club run
 * achievements. Defaults to true; the committee turns it off for things
 * listed as runs but that are not really a club event, such as parkrun
 * tourism, so a check-in there still records "did you make it" but earns
 * no badge (D160).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['session_series', 'sessions'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->boolean('counts_for_achievements')->default(true);
            });
        }
    }

    public function down(): void
    {
        foreach (['session_series', 'sessions'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('counts_for_achievements');
            });
        }
    }
};
