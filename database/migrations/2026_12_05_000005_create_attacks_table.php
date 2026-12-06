<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The attack screen: an attack being set up (weapon, bonus/penalty tags) by the attacker's player and
 * the Overseer, its roll, and the defender confirming the damage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attacks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('encounter_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attacker_id')->constrained('combatants')->cascadeOnDelete();
            $table->foreignId('target_id')->constrained('combatants')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who started it
            // setup → (rolled) confirm → applied | disputed → applied/cancelled; or missed; or cancelled
            $table->string('status')->default('setup');
            $table->json('setup');                       // weapon, damage, called shot, on-hit effects, reaction
            $table->json('tags');                        // bonus / penalty / defense tags, each on or off
            $table->unsignedInteger('version')->default(1); // bumps on every change, so "roll" means "roll this"
            $table->boolean('attacker_ready')->default(false);
            $table->boolean('overseer_ready')->default(false);
            $table->boolean('overseer_only')->default(false); // the Overseer runs the attacker: only she rolls
            $table->json('result')->nullable();
            $table->timestamps();
            $table->index(['encounter_id', 'status']);
        });
        // attacks from before the attack screen that were still waiting for a defense reaction
        DB::table('encounter_actions')->where('type', 'attack')->where('status', 'pending')
            ->update(['status' => 'done']);
    }

    public function down(): void
    {
        Schema::dropIfExists('attacks');
    }
};
