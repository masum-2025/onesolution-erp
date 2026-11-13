<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-4a: the exam routine's rooms and invigilators, and exam attendance.
 *
 * - exm_paper_rooms: where a paper is sat, for one section or the whole
 *   class (section empty): a Timetable room (room_id) or a room named by
 *   hand when Timetable is off (room_name keeps the name either way).
 * - exm_invigilators: who watches a room during that paper (HRM employees).
 * - exm_sittings: who sat a paper and who was absent, per student; taken on
 *   a phone, offline-safe (op_id once, version read).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exm_paper_rooms', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('exam_id');
            $table->ulid('paper_id');
            // Empty: the whole class sits here.
            $table->ulid('section_id')->nullable();
            $table->ulid('room_id')->nullable();
            $table->string('room_name', 60);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['organization_id', 'paper_id'], 'exm_paper_rooms_paper_index');
            $table->index(['organization_id', 'exam_id'], 'exm_paper_rooms_exam_index');
        });

        Schema::create('exm_invigilators', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('paper_room_id');
            $table->ulid('paper_id');
            $table->ulid('employee_id');
            $table->timestamps();

            $table->unique(['paper_room_id', 'employee_id'], 'exm_invigilators_unique');
            $table->index(['organization_id', 'employee_id'], 'exm_invigilators_employee_index');
            $table->index(['organization_id', 'paper_id'], 'exm_invigilators_paper_index');
        });

        Schema::create('exm_sittings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('exam_id');
            $table->ulid('paper_id');
            $table->ulid('section_id');
            $table->ulid('student_id');
            $table->boolean('present');
            $table->ulid('marked_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['paper_id', 'student_id'], 'exm_sittings_student_unique');
            $table->unique(['organization_id', 'op_id'], 'exm_sittings_op_unique');
            $table->index(['organization_id', 'paper_id', 'section_id'], 'exm_sittings_section_index');
        });
    }

    public function down(): void
    {
        foreach (['exm_sittings', 'exm_invigilators', 'exm_paper_rooms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
