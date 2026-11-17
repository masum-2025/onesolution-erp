<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-10: the calendar's own events. Holidays stay with Student attendance
 * (students) and Attendance (staff); exam days with Exams. The calendar
 * reads them through their public services.
 *
 * - calendar_events: a dated event of the company (or one campus): title and
 *   description per language, place, from and to days with optional local
 *   times, a kind (for colour), who it is for (everyone, staff, families;
 *   optionally some classes), an optional private picture, and whether the
 *   website shows it. op_id makes a resent create count once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            // Null: the whole company; otherwise one campus (and the units below it).
            $table->ulid('unit_id')->nullable();
            $table->json('title');
            $table->json('description')->nullable();
            $table->string('place', 150)->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            // Local times "HH:MM"; both null: all day.
            $table->char('starts_at', 5)->nullable();
            $table->char('ends_at', 5)->nullable();
            $table->string('kind', 20)->default('event');
            $table->string('audience', 20)->default('everyone');
            // Null: every class; otherwise only these classes' families see it.
            $table->json('level_ids')->nullable();
            $table->string('picture_path', 300)->nullable();
            $table->string('picture_mime', 50)->nullable();
            $table->boolean('show_on_website')->default(false);
            $table->ulid('created_by');
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['organization_id', 'starts_on'], 'calendar_events_day_index');
            $table->index(['organization_id', 'show_on_website', 'ends_on'], 'calendar_events_web_index');
            $table->unique(['organization_id', 'op_id'], 'calendar_events_op_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_events');
    }
};
