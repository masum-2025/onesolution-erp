<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ATT-BRK: what a self check-in tap was (in, break_start, break_end, out);
 * null for machines, HR and older punches (first = in, last = out). A day
 * keeps the break minutes measured from those taps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('att_punches', function (Blueprint $table) {
            $table->string('kind', 12)->nullable();
        });
        Schema::table('att_days', function (Blueprint $table) {
            $table->unsignedSmallInteger('break_minutes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('att_punches', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
        Schema::table('att_days', function (Blueprint $table) {
            $table->dropColumn('break_minutes');
        });
    }
};
