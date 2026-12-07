<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drawn/held weapons and the Action Point economy of a turn.
 *
 * - character_items.held: which hand an item is in ("main", "off", or "both" for two hands). An equipped
 *   weapon sits in a holster/sheath; a held one is in hand and ready.
 * - combatants: AP spent this turn, the Overseer's AP adjustment, movement bought (walking/running, and how
 *   much of it a charge, run & gun or reload has already reused), held AP waiting for a trigger, and
 *   `prep` (aiming, a charged weapon, a rested or mounted gun).
 * - encounters: the team that gets a surprise round, and the turn a held turn interrupted.
 * - ground_items: what has been dropped during an encounter, to be picked up again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('character_items', function (Blueprint $table) {
            $table->string('held', 4)->nullable()->after('equipped');
        });

        Schema::table('combatants', function (Blueprint $table) {
            $table->unsignedSmallInteger('ap_spent')->default(0)->after('reactions_used');
            $table->smallInteger('ap_adjust')->default(0)->after('ap_spent');
            $table->unsignedSmallInteger('move_walk')->default(0)->after('ap_adjust');
            $table->unsignedSmallInteger('move_run')->default(0)->after('move_walk');
            $table->unsignedSmallInteger('move_shared')->default(0)->after('move_run');
            $table->unsignedSmallInteger('held_ap')->nullable()->after('move_shared');
            $table->boolean('held_request')->default(false)->after('held_ap');
            $table->json('prep')->nullable()->after('held_request');
        });

        Schema::table('encounters', function (Blueprint $table) {
            $table->string('surprise_team')->nullable()->after('round');
            $table->unsignedBigInteger('interrupted_id')->nullable()->after('current_combatant_id');
        });

        Schema::create('ground_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('encounter_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('category')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->json('condition')->nullable();
            $table->string('notes')->nullable();
            $table->json('data')->nullable();
            $table->string('dropped_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ground_items');
        Schema::table('encounters', fn (Blueprint $t) => $t->dropColumn(['surprise_team', 'interrupted_id']));
        Schema::table('combatants', fn (Blueprint $t) => $t->dropColumn(['ap_spent', 'ap_adjust', 'move_walk', 'move_run', 'move_shared', 'held_ap', 'held_request', 'prep']));
        Schema::table('character_items', fn (Blueprint $t) => $t->dropColumn('held'));
    }
};
