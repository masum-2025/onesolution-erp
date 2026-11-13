<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-1: class routine.
 *
 * - tt_bell_schedules: a campus's bell times, one per shift (morning, day…).
 * - tt_periods: the periods of a bell schedule (1st, 2nd, tiffin…), local "HH:MM".
 * - tt_rooms: rooms of a campus (class room, lab, hall). One in use is switched off, never deleted.
 * - tt_timetables: one routine per section of a session, on one bell schedule.
 *   The session's dates are kept here, so clash checks across sessions that run
 *   at the same time need no other module.
 * - tt_slots: a period of the week: day, period, subject, teacher (HRM employee),
 *   room, and a group label for split classes (practical A / B). Its period's
 *   times are kept on it for clash checks; op_id makes a resent add harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tt_bell_schedules', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            // Education's shift list item (null: every shift of the campus).
            $table->ulid('shift_id')->nullable();
            $table->json('name');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'unit_id'], 'tt_bells_unit_index');
        });

        Schema::create('tt_periods', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('bell_schedule_id');
            $table->unsignedSmallInteger('number');
            $table->json('name');
            $table->char('starts_at', 5);
            $table->char('ends_at', 5);
            // Tiffin, prayer or assembly: no class is put in it.
            $table->boolean('is_break')->default(false);
            $table->timestamps();

            $table->unique(['organization_id', 'bell_schedule_id', 'number'], 'tt_periods_number_unique');
        });

        Schema::create('tt_rooms', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('name', 60);
            $table->string('code', 20)->nullable();
            $table->string('kind', 20)->default('classroom');
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'unit_id', 'name'], 'tt_rooms_name_unique');
        });

        Schema::create('tt_timetables', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            // The section's campus, session and level, kept for listing without Education.
            $table->ulid('unit_id');
            $table->ulid('session_id');
            $table->ulid('section_id');
            $table->ulid('level_id');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->ulid('bell_schedule_id');
            $table->string('status', 20)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'section_id'], 'tt_timetables_section_unique');
            $table->index(['organization_id', 'unit_id', 'starts_on', 'ends_on'], 'tt_timetables_unit_index');
            $table->unique(['organization_id', 'op_id'], 'tt_timetables_op_unique');
        });

        Schema::create('tt_slots', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('timetable_id');
            $table->char('day', 3);
            $table->ulid('period_id');
            $table->char('starts_at', 5);
            $table->char('ends_at', 5);
            $table->ulid('subject_id');
            $table->ulid('teacher_id')->nullable();
            $table->ulid('room_id')->nullable();
            $table->string('group_label', 40)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'timetable_id', 'day'], 'tt_slots_timetable_index');
            $table->index(['organization_id', 'teacher_id', 'day'], 'tt_slots_teacher_index');
            $table->index(['organization_id', 'room_id', 'day'], 'tt_slots_room_index');
            $table->unique(['organization_id', 'op_id'], 'tt_slots_op_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tt_slots');
        Schema::dropIfExists('tt_timetables');
        Schema::dropIfExists('tt_rooms');
        Schema::dropIfExists('tt_periods');
        Schema::dropIfExists('tt_bell_schedules');
    }
};
