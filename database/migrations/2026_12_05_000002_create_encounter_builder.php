<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Encounter builder: encounters can be drafted before a party is picked, NPCs carry a CR, an XP value
 * and stat block extras, and turn based mode tracks alternating initiative, bonus actions and reactions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('encounters', function (Blueprint $table) {
            $table->foreignId('gm_id')->nullable()->after('id')->constrained('users')->cascadeOnDelete();
            $table->text('notes')->nullable()->after('name');
            $table->string('initiative')->default('overseer')->after('status'); // overseer (she picks) | alternating
            $table->string('next_side')->nullable()->after('initiative');       // players | overseer
        });
        // drafts don't have a party yet
        Schema::table('encounters', fn (Blueprint $table) => $table->unsignedBigInteger('party_id')->nullable()->change());
        DB::table('encounters')->whereNull('gm_id')->update([
            'gm_id' => DB::raw('(select gm_id from parties where parties.id = encounters.party_id)'),
        ]);

        Schema::table('combatants', function (Blueprint $table) {
            $table->unsignedTinyInteger('bonus_actions')->default(1)->after('acted');
            $table->unsignedTinyInteger('bonus_used')->default(0)->after('bonus_actions');
            $table->unsignedTinyInteger('reactions')->default(1)->after('bonus_used');
            $table->unsignedTinyInteger('reactions_used')->default(0)->after('reactions');
        });

        Schema::table('characters', function (Blueprint $table) {
            $table->string('cr')->nullable()->after('level');                  // challenge rating, e.g. "3"
            $table->unsignedInteger('xp_value')->nullable()->after('cr');     // XP for defeating them
            $table->json('npc_data')->nullable()->after('xp_value');          // size, movement, defense dice… from a stat block
        });
    }

    public function down(): void
    {
        Schema::table('characters', fn (Blueprint $t) => $t->dropColumn(['cr', 'xp_value', 'npc_data']));
        Schema::table('combatants', fn (Blueprint $t) => $t->dropColumn(['bonus_actions', 'bonus_used', 'reactions', 'reactions_used']));
        Schema::table('encounters', function (Blueprint $table) {
            $table->dropConstrainedForeignId('gm_id');
            $table->dropColumn(['notes', 'initiative', 'next_side']);
        });
    }
};
