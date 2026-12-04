<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parties (game sessions), the things a party travels with, status effects and turn based mode.
 *
 * Mounts, pets, beasts of burden, NPCs and vehicles all live in the characters table with a
 * different "kind", so inventories, item sending, damage and effects work the same for all of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parties', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('gm_id')->constrained('users')->cascadeOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('party_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('invited'); // invited | joined
            $table->timestamps();
            $table->unique(['party_id', 'user_id']);
        });

        Schema::table('characters', function (Blueprint $table) {
            $table->string('kind')->default('character')->after('user_id'); // character | npc | mount | pet | beast | vehicle
            $table->foreignId('party_id')->nullable()->after('kind')->constrained()->nullOnDelete();
            $table->boolean('active')->default(true)->after('party_id');
            $table->json('hit_locations')->nullable()->after('hp_current'); // custom anatomy: [{key,label,max}]
            $table->index(['party_id', 'kind']);
        });

        Schema::table('character_items', function (Blueprint $table) {
            $table->json('condition')->nullable()->after('equipped'); // armour hp per location, etc.
        });

        Schema::create('status_effects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('character_id')->constrained()->cascadeOnDelete();
            $table->string('key')->nullable();          // catalogue key (bleeding, burning…) or null for custom
            $table->string('name');
            $table->boolean('positive')->default(false);
            $table->unsignedSmallInteger('die_size')->nullable(); // status die, e.g. 6 for a d6
            $table->unsignedSmallInteger('die_value')->nullable(); // current value, ticks down by 1
            $table->string('ticks')->default('start'); // start | end | none (when the die drops)
            $table->string('location')->nullable();     // crippled limb, etc.
            $table->text('notes')->nullable();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('encounters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('status')->default('active'); // active | ended
            $table->unsignedInteger('round')->default(1);
            $table->unsignedBigInteger('current_combatant_id')->nullable();
            $table->timestamps();
        });

        Schema::create('combatants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('encounter_id')->constrained()->cascadeOnDelete();
            $table->foreignId('character_id')->constrained()->cascadeOnDelete();
            $table->string('team')->default('green');
            $table->unsignedInteger('sort')->default(0);
            $table->boolean('acted')->default(false);   // has had a turn this round
            $table->unsignedBigInteger('riding_id')->nullable(); // combatant being ridden
            $table->timestamps();
            $table->unique(['encounter_id', 'character_id']);
        });

        Schema::create('encounter_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('encounter_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('combatants')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->constrained('combatants')->nullOnDelete();
            $table->string('type');                      // attack | give | assist | ride | damage | effect | note …
            $table->string('status')->default('done');   // pending (waiting for a reaction) | done
            $table->text('summary');
            $table->json('data')->nullable();
            $table->timestamps();
            $table->index(['encounter_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('encounter_actions');
        Schema::dropIfExists('combatants');
        Schema::dropIfExists('encounters');
        Schema::dropIfExists('status_effects');
        Schema::table('character_items', fn (Blueprint $t) => $t->dropColumn('condition'));
        Schema::table('characters', function (Blueprint $table) {
            $table->dropIndex(['party_id', 'kind']);
            $table->dropConstrainedForeignId('party_id');
            $table->dropColumn(['kind', 'active', 'hit_locations']);
        });
        Schema::dropIfExists('party_user');
        Schema::dropIfExists('parties');
    }
};
