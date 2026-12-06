<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Perks a character's player has hearted (planning a build), shown first when picking perks. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table) {
            $table->json('favourite_perks')->nullable()->after('starting_perks');
        });
    }

    public function down(): void
    {
        Schema::table('characters', fn (Blueprint $t) => $t->dropColumn('favourite_perks'));
    }
};
