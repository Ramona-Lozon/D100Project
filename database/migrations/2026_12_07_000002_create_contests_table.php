<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opposed checks in turn based mode: grapple and push. The attacker starts one (spending the AP), the
 * target's side picks how to resist, then both checks are rolled and the result applied.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('encounter_id')->constrained()->cascadeOnDelete();
            $table->string('kind');                       // grapple | push
            $table->foreignId('attacker_id')->constrained('combatants')->cascadeOnDelete();
            $table->foreignId('target_id')->constrained('combatants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('waiting'); // waiting | resolved | cancelled
            $table->unsignedSmallInteger('ap')->default(0);
            $table->json('result')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contests');
    }
};
