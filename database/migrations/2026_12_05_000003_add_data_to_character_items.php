<?php

use App\Models\Character;
use App\Models\StatBlock;
use App\Services\StatBlockAttacks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stats that belong to this one inventory row rather than the catalogue item: a stat block NPC's
 * attacks (their own damage, AP, hit and skill), and natural weapons like claws that aren't items at all.
 * Anything here overrides the catalogue item's data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('character_items', function (Blueprint $table) {
            $table->json('data')->nullable()->after('notes');
        });

        // NPCs already added from the compendium get their stat block's attacks as equipped weapons too
        $attacks = app(StatBlockAttacks::class);
        foreach (Character::whereNotNull('npc_data->stat_block_id')->get() as $npc) {
            $block = StatBlock::find($npc->npc_data['stat_block_id']);
            if ($block && ! $npc->items()->whereNotNull('data')->exists()) {
                $attacks->equip($npc, $block->data['attacks'] ?? null);
            }
        }
    }

    public function down(): void
    {
        Schema::table('character_items', fn (Blueprint $t) => $t->dropColumn('data'));
    }
};
