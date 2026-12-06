<?php

use App\Game\Vdsg;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Levelling up: unspent skill points and perk points, and the perks picked at character creation
 * (kept when a character is reset to level 1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table) {
            $table->unsignedInteger('skill_points')->default(0)->after('xp');
            $table->unsignedInteger('perk_points')->default(0)->after('skill_points');
            $table->json('starting_perks')->nullable()->after('perks');
        });

        // characters made before this: their creation perk is the first one; points they'd have earned
        // by now, minus what their current ranks and perks would have cost, are left to spend
        foreach (DB::table('characters')->where('kind', 'character')->get() as $c) {
            $perks = json_decode($c->perks ?? '[]', true) ?: [];
            $ranks = json_decode($c->skill_ranks ?? '[]', true) ?: [];
            $level = max(1, (int) $c->level);
            $spent = array_sum(array_map(fn ($r) => Vdsg::rankCost(0, (int) $r), $ranks));
            $levelPerks = count(array_filter(range(2, max(2, $level)), fn ($l) => $l <= $level && Vdsg::grantsPerk($l)));
            DB::table('characters')->where('id', $c->id)->update([
                'starting_perks' => json_encode(array_slice($perks, 0, 1)),
                'skill_points' => max(0, Vdsg::SKILL_POINTS_PER_LEVEL * ($level - 1) - $spent),
                'perk_points' => max(0, $levelPerks - max(0, count($perks) - 1)),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('characters', fn (Blueprint $t) => $t->dropColumn(['skill_points', 'perk_points', 'starting_perks']));
    }
};
