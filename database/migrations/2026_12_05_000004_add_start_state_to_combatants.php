<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How each combatant was when the encounter started (or when they joined it): HP, armour, effects,
 * items, caps and rads. Restarting an encounter puts everyone back to this.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('combatants', function (Blueprint $table) {
            $table->json('start_state')->nullable()->after('riding_id');
        });
    }

    public function down(): void
    {
        Schema::table('combatants', fn (Blueprint $t) => $t->dropColumn('start_state'));
    }
};
