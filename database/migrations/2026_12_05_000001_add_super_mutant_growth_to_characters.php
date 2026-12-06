<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Super mutant Continued Growth: how much they've grown, and which 1000-rad thresholds were checked. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table) {
            $table->unsignedTinyInteger('growth')->default(0)->after('mutations');
            $table->unsignedInteger('growth_rads_checked')->default(0)->after('growth'); // number of 1000-rad checks made
            $table->boolean('behemoth')->default(false)->after('growth_rads_checked');
        });
    }

    public function down(): void
    {
        Schema::table('characters', fn (Blueprint $t) => $t->dropColumn(['growth', 'growth_rads_checked', 'behemoth']));
    }
};
