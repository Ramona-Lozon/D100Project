<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rounds loaded in a magazine weapon. Null means it hasn't been fired yet: a full magazine. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('character_items', fn (Blueprint $t) => $t->unsignedInteger('loaded')->nullable()->after('held'));
    }

    public function down(): void
    {
        Schema::table('character_items', fn (Blueprint $t) => $t->dropColumn('loaded'));
    }
};
