<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('characters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('concept')->nullable();
            $table->text('backstory')->nullable();

            // builder choices
            $table->string('phenotype_key');
            $table->string('subtype_key')->nullable();
            $table->foreignId('origin_id')->nullable()->constrained()->nullOnDelete();
            $table->string('origin_tag_skill')->nullable();
            $table->json('base_abilities');           // scores bought with the 35 points
            $table->char('ability_bonus_choice', 1)->nullable(); // "+1 to one stat" choice
            $table->json('tag_skills');               // chosen tag skills (origin tag stored separately)
            $table->json('traits')->nullable();       // trait ids
            $table->json('perks')->nullable();        // perk ids
            $table->json('mutations')->nullable();    // mutation ids

            // derived (recalculated by App\Game\Vdsg::recalculate)
            $table->json('abilities');
            $table->json('ability_max');
            $table->integer('hp_modifier')->default(0);
            $table->unsignedTinyInteger('ap_max')->default(6);

            // play state
            $table->unsignedTinyInteger('level')->default(1);
            $table->unsignedInteger('xp')->default(0);
            $table->integer('caps')->default(0);
            $table->unsignedInteger('rads')->default(0);
            $table->unsignedTinyInteger('fatigue')->default(0);
            $table->unsignedTinyInteger('special_dice')->default(0);
            $table->json('hp_current')->nullable();   // per hit location
            $table->json('skill_ranks')->nullable();  // {"Handguns": 2}
            $table->json('skill_bonus')->nullable();  // GM adjustments {"Stealth": 15}
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('character_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('character_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');              // copied so custom/renamed items work
            $table->string('category')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->boolean('equipped')->default(false);
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('item_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_character_id')->constrained('characters')->cascadeOnDelete();
            $table->foreignId('to_character_id')->constrained('characters')->cascadeOnDelete();
            $table->foreignId('sent_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('category')->nullable();
            $table->string('notes')->nullable();
            $table->unsignedInteger('quantity');
            $table->string('message')->nullable();
            $table->string('status')->default('pending'); // pending | accepted | declined | cancelled
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['to_character_id', 'status']);
        });

        Schema::create('dice_rolls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('character_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type');         // expression | check
            $table->string('label')->nullable(); // e.g. "Handguns check"
            $table->string('expression')->nullable();
            $table->integer('total');
            $table->json('detail');
            $table->boolean('is_private')->default(false); // only the roller and GMs can see it
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['dice_rolls', 'item_transfers', 'character_items', 'characters'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
