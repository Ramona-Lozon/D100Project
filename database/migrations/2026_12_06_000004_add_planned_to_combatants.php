<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * combatants.planned: added in the encounter builder (true), or joined when the encounter started or
 * mid-fight (false). Resetting an encounter keeps only the planned ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('combatants', function (Blueprint $table) {
            $table->boolean('planned')->default(true)->after('start_state');
        });

        // Encounters already started: players' characters almost always joined at the start.
        $ids = DB::table('combatants')
            ->join('encounters', 'encounters.id', '=', 'combatants.encounter_id')
            ->join('characters', 'characters.id', '=', 'combatants.character_id')
            ->where('encounters.status', '!=', 'draft')
            ->whereColumn('characters.user_id', '!=', 'encounters.gm_id')
            ->pluck('combatants.id');
        DB::table('combatants')->whereIn('id', $ids)->update(['planned' => false]);
    }

    public function down(): void
    {
        Schema::table('combatants', fn (Blueprint $t) => $t->dropColumn('planned'));
    }
};
