<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-12: syllabus and lesson plan.
 *
 * - lesson_plan_syllabi: the syllabus of a subject for a class in a session
 *   (one per session, class and subject), with an optional file (PDF or a
 *   picture, private) and a note.
 * - lesson_plan_lessons: its lessons (chapters), in order.
 * - lesson_plan_topics: each lesson's topics, in order, with how many
 *   periods a topic takes (optional).
 * - lesson_plan_progress: one topic in one section: planned start and end
 *   days, the day it was taught, by whom, a note, and the lecture or
 *   homework it links to (EducationLectures ids, no foreign key). Sections
 *   of one class move at their own pace. op_id makes a resent tick count
 *   once; version stops two people overwriting each other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lesson_plan_syllabi', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('session_id');
            $table->ulid('level_id');
            $table->ulid('subject_id');
            $table->text('note')->nullable();
            $table->string('file_path', 300)->nullable();
            $table->string('file_name', 150)->nullable();
            $table->string('file_mime', 100)->nullable();
            $table->unsignedInteger('file_size_bytes')->nullable();
            $table->ulid('created_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['organization_id', 'session_id', 'level_id', 'subject_id'], 'lesson_plan_syllabi_unique');
        });

        Schema::create('lesson_plan_lessons', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('syllabus_id');
            $table->string('title', 200);
            $table->text('note')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['organization_id', 'syllabus_id', 'sort_order'], 'lesson_plan_lessons_syllabus_index');
        });

        Schema::create('lesson_plan_topics', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('syllabus_id');
            $table->ulid('lesson_id');
            $table->string('title', 200);
            $table->text('note')->nullable();
            $table->unsignedSmallInteger('periods')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['organization_id', 'lesson_id', 'sort_order'], 'lesson_plan_topics_lesson_index');
            $table->index(['organization_id', 'syllabus_id'], 'lesson_plan_topics_syllabus_index');
        });

        Schema::create('lesson_plan_progress', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('syllabus_id');
            $table->ulid('topic_id');
            $table->ulid('section_id');
            $table->ulid('subject_id');
            $table->date('planned_start')->nullable();
            $table->date('planned_end')->nullable();
            $table->date('done_on')->nullable();
            $table->ulid('done_by')->nullable();
            $table->ulid('teacher_id')->nullable();
            $table->text('note')->nullable();
            $table->ulid('lecture_id')->nullable();
            $table->ulid('homework_id')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['organization_id', 'topic_id', 'section_id'], 'lesson_plan_progress_unique');
            $table->unique(['organization_id', 'op_id'], 'lesson_plan_progress_op_unique');
            $table->index(['organization_id', 'section_id', 'subject_id'], 'lesson_plan_progress_section_index');
            $table->index(['organization_id', 'done_on'], 'lesson_plan_progress_done_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_plan_progress');
        Schema::dropIfExists('lesson_plan_topics');
        Schema::dropIfExists('lesson_plan_lessons');
        Schema::dropIfExists('lesson_plan_syllabi');
    }
};
