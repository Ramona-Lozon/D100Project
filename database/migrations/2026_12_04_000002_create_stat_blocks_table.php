<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** NPC and creature stat blocks from the Overseer's Handbook (Overseer-only in the compendium). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stat_blocks', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('category');          // Named NPC | Humanoid | Creature
            $table->string('type')->nullable();  // e.g. Robot, Mutant Animal (Bug)
            $table->string('cr')->nullable();    // e.g. 3 CR (150xp)
            $table->json('data');
            $table->timestamps();
            $table->unique(['category', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stat_blocks');
    }
};
