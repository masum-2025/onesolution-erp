<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** FF-1a: the outlet or dealer point a timer tap was made at (Attendance's FieldWork contract), with its name then. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('att_timer_marks', function (Blueprint $table) {
            $table->ulid('place_id')->nullable();
            $table->string('place_name', 150)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('att_timer_marks', function (Blueprint $table) {
            $table->dropColumn(['place_id', 'place_name']);
        });
    }
};
