<?php

use App\Models\Character;
use App\Services\StatBlockAttacks;
use Illuminate\Database\Migrations\Migration;

/**
 * NPCs made before drawn weapons existed: put the first weapon from their stat block in hand (a pair for
 * Ambidextrous NPCs), the same as new ones get. NPCs already holding something are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $attacks = app(StatBlockAttacks::class);
        Character::where('kind', Character::NPC)->whereNotNull('npc_data')->each(fn (Character $npc) => $attacks->drawExisting($npc));
    }

    public function down(): void
    {
        // nothing to undo: weapons in hand are just weapons in hand
    }
};
