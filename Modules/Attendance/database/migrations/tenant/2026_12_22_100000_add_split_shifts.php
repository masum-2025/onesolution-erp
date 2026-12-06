<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ATT-5: a shift may have a second part the same day (10:00-14:00 and
 * 18:00-22:00), and a day keeps how each part went.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('att_shifts', function (Blueprint $table) {
            $table->unsignedSmallInteger('second_start_minute')->nullable()->after('end_minute');
            $table->unsignedSmallInteger('second_end_minute')->nullable()->after('second_start_minute');
        });
        Schema::table('att_days', function (Blueprint $table) {
            $table->json('parts')->nullable()->after('last_out_at');
        });
    }

    public function down(): void
    {
        Schema::table('att_days', function (Blueprint $table) {
            $table->dropColumn('parts');
        });
        Schema::table('att_shifts', function (Blueprint $table) {
            $table->dropColumn(['second_start_minute', 'second_end_minute']);
        });
    }
};
