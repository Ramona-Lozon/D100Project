<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which defeated enemies' XP the party has already been given, so ending twice doesn't pay twice. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('encounters', fn (Blueprint $t) => $t->json('xp_awarded')->nullable()->after('interrupted_id'));
    }

    public function down(): void
    {
        Schema::table('encounters', fn (Blueprint $t) => $t->dropColumn('xp_awarded'));
    }
};
