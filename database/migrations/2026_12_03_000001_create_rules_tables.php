<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reference data from the VDSG spreadsheet (filled by RulesSeeder).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skills', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('category'); // combat | vocational
            $table->json('abilities');  // e.g. ["S","A"]
            $table->timestamps();
        });

        Schema::create('phenotypes', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('size')->nullable();
            $table->unsignedTinyInteger('hp_multiplier')->default(2);
            $table->string('speed')->nullable();
            $table->string('unarmed')->nullable();
            $table->json('modifiers')->nullable();
            $table->json('features')->nullable();
            $table->json('subtypes')->nullable();
            $table->timestamps();
        });

        Schema::create('origins', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->text('description')->nullable();
            $table->json('tag_skills')->nullable();
            $table->json('knowledge')->nullable();
            $table->text('feature')->nullable();
            $table->text('starting_items')->nullable();
            $table->timestamps();
        });

        Schema::create('traits', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->text('requirements')->nullable();
            $table->text('description')->nullable();
            $table->json('modifiers')->nullable();
            $table->timestamps();
        });

        Schema::create('perks', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('tree')->nullable();
            $table->unsignedTinyInteger('level')->default(1);
            $table->string('ability_requirement')->nullable();
            $table->string('skill_requirement')->nullable();
            $table->text('misc_requirement')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('mutations', function (Blueprint $table) {
            $table->id();
            $table->string('roll')->nullable();
            $table->string('name');
            $table->text('effects')->nullable();
            $table->text('description')->nullable();
            $table->json('modifiers')->nullable();
            $table->timestamps();
        });

        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('category')->index(); // spreadsheet tab, e.g. Weapons
            $table->string('section')->nullable(); // e.g. Handguns
            $table->decimal('value', 10, 2)->nullable();
            $table->decimal('space', 8, 2)->nullable();
            $table->json('data')->nullable(); // the rest of the row (damage, effects, ...)
            $table->timestamps();
            $table->index(['category', 'name']);
        });
    }

    public function down(): void
    {
        foreach (['items', 'mutations', 'perks', 'traits', 'origins', 'phenotypes', 'skills'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
