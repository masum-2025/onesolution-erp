<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-13: online exams.
 *
 * - oex_instructions: text a student reads before a test starts.
 * - oex_questions: the question bank of a class's subject: difficulty,
 *   type (single, multi, true_false, fill_blank, short), marks in
 *   hundredths, an optional private image; answer_key holds what a
 *   true/false or fill-in-the-blank question takes as right.
 * - oex_question_options: choices of a single or multiple answer question.
 * - oex_tests: a timed test of a subject for sections of a class, open
 *   between two moments (UTC): fixed questions or drawn by difficulty,
 *   attempts, pass mark, negative marking, when answers are shown; may be
 *   linked to an exam paper part (EducationExams) to send its marks.
 * - oex_test_sections / oex_test_questions: the sections and the picked questions.
 * - oex_attempts: a student's try; the server's due time is the timer; the
 *   paper (questions, option order, marks) is fixed at the start; one
 *   active device by a key (hashed).
 * - oex_answers: one per question of an attempt, saved one by one (op_id,
 *   seq so an older save never overwrites a newer one), marked by itself or
 *   by a teacher (short answers).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oex_instructions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('title', 150);
            $table->text('body');
            $table->boolean('is_active')->default(true);
            $table->ulid('created_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['organization_id', 'unit_id', 'is_active'], 'oex_instructions_unit_index');
        });

        Schema::create('oex_questions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('level_id');
            $table->ulid('subject_id');
            $table->string('difficulty', 10);
            $table->string('type', 15);
            $table->text('body');
            $table->string('image_path', 300)->nullable();
            $table->string('image_mime', 50)->nullable();
            $table->unsignedInteger('marks_centi');
            $table->json('answer_key')->nullable();
            $table->text('explanation')->nullable();
            $table->boolean('is_active')->default(true);
            $table->ulid('created_by');
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['organization_id', 'level_id', 'subject_id', 'is_active', 'difficulty'], 'oex_questions_bank_index');
            $table->unique(['organization_id', 'op_id'], 'oex_questions_op_unique');
        });

        Schema::create('oex_question_options', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('question_id');
            $table->string('body', 500);
            $table->boolean('is_correct')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['organization_id', 'question_id'], 'oex_options_question_index');
        });

        Schema::create('oex_tests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('session_id');
            $table->ulid('level_id');
            $table->ulid('subject_id');
            $table->ulid('instruction_id')->nullable();
            $table->string('title', 150);
            $table->text('note')->nullable();
            $table->unsignedSmallInteger('minutes');
            $table->timestamp('opens_at');
            $table->timestamp('closes_at');
            $table->unsignedTinyInteger('max_attempts');
            $table->string('pass_type', 10);
            $table->unsignedSmallInteger('pass_percent')->nullable();
            $table->unsignedInteger('pass_marks_centi')->nullable();
            $table->unsignedTinyInteger('negative_percent')->default(0);
            $table->boolean('shuffle_questions')->default(true);
            $table->boolean('shuffle_options')->default(true);
            $table->string('question_mode', 10)->default('fixed');
            $table->unsignedSmallInteger('draw_easy')->default(0);
            $table->unsignedSmallInteger('draw_medium')->default(0);
            $table->unsignedSmallInteger('draw_hard')->default(0);
            $table->unsignedInteger('marks_each_centi')->nullable();
            $table->string('show_answers', 15);
            $table->string('status', 15)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->ulid('exam_part_id')->nullable();
            $table->timestamp('sent_to_paper_at')->nullable();
            $table->ulid('created_by');
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['organization_id', 'unit_id', 'status', 'opens_at'], 'oex_tests_unit_index');
            $table->index(['organization_id', 'level_id', 'subject_id'], 'oex_tests_subject_index');
            $table->unique(['organization_id', 'op_id'], 'oex_tests_op_unique');
        });

        Schema::create('oex_test_sections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('test_id');
            $table->ulid('section_id');
            $table->timestamps();
            $table->unique(['organization_id', 'test_id', 'section_id'], 'oex_test_sections_unique');
            $table->index(['organization_id', 'section_id'], 'oex_test_sections_section_index');
        });

        Schema::create('oex_test_questions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('test_id');
            $table->ulid('question_id');
            $table->unsignedInteger('marks_centi');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['organization_id', 'test_id', 'question_id'], 'oex_test_questions_unique');
            $table->index(['organization_id', 'question_id'], 'oex_test_questions_question_index');
        });

        Schema::create('oex_attempts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('test_id');
            $table->ulid('student_id');
            $table->unsignedTinyInteger('number');
            $table->ulid('started_by');
            $table->timestamp('started_at');
            $table->timestamp('due_at');
            $table->timestamp('finished_at')->nullable();
            $table->string('finished_by', 10)->nullable();
            $table->string('status', 15)->default('in_progress');
            $table->integer('score_centi')->nullable();
            $table->unsignedInteger('full_centi');
            $table->boolean('passed')->nullable();
            $table->json('paper');
            $table->char('session_hash', 64);
            $table->ulid('marked_by')->nullable();
            $table->timestamp('marked_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['organization_id', 'test_id', 'student_id', 'number'], 'oex_attempts_number_unique');
            $table->index(['organization_id', 'status', 'due_at'], 'oex_attempts_due_index');
            $table->index(['organization_id', 'student_id'], 'oex_attempts_student_index');
        });

        Schema::create('oex_answers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('attempt_id');
            $table->ulid('question_id');
            $table->json('option_ids')->nullable();
            $table->string('text', 2000)->nullable();
            $table->unsignedInteger('seq')->default(0);
            $table->string('op_id', 64)->nullable();
            $table->timestamp('saved_at');
            $table->integer('marks_centi')->nullable();
            $table->boolean('is_correct')->nullable();
            $table->ulid('marked_by')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'attempt_id', 'question_id'], 'oex_answers_question_unique');
            $table->unique(['organization_id', 'op_id'], 'oex_answers_op_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oex_answers');
        Schema::dropIfExists('oex_attempts');
        Schema::dropIfExists('oex_test_questions');
        Schema::dropIfExists('oex_test_sections');
        Schema::dropIfExists('oex_tests');
        Schema::dropIfExists('oex_question_options');
        Schema::dropIfExists('oex_questions');
        Schema::dropIfExists('oex_instructions');
    }
};
