<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Player characters (made with "+ New character") were stored with kind "character", the same word as the
 * table itself, which made them easy to confuse with NPCs. They are now kind "pc"; NPCs stay "npc".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', fn (Blueprint $t) => $t->string('kind')->default('pc')->change());
        DB::table('characters')->where('kind', 'character')->update(['kind' => 'pc']);
    }

    public function down(): void
    {
        DB::table('characters')->where('kind', 'pc')->update(['kind' => 'character']);
        Schema::table('characters', fn (Blueprint $t) => $t->string('kind')->default('character')->change());
    }
};
