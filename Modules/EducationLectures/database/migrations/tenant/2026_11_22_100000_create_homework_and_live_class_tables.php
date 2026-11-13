<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-5: homework and live classes.
 *
 * - lec_homework: work a teacher gives a section in a subject, with a due
 *   day (the institution's local day) and optional full marks. Draft,
 *   published, closed (no more submissions) or withdrawn with a reason.
 * - lec_submissions: one per student per homework; marked late when sent
 *   after the due day; the teacher's marks and comment, or "do it again".
 * - lec_homework_files: files of a homework (homework_id) or of a
 *   submission (submission_id), on the private disk.
 * - lec_live_classes: a meeting link (any site the rules allow) for a
 *   subject of a section at a time (UTC); a teacher or a section is never
 *   in two at once. The passcode is stored encrypted.
 * - lec_live_attendance: who joined (from the portal) and who the teacher
 *   marked present or absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lec_homework', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('session_id');
            $table->ulid('section_id');
            $table->ulid('subject_id');
            $table->ulid('teacher_id')->nullable();
            $table->ulid('posted_by');
            $table->string('title', 150);
            $table->text('body')->nullable();
            $table->date('given_on');
            $table->date('due_on');
            $table->unsignedSmallInteger('full_marks')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->ulid('withdrawn_by')->nullable();
            $table->string('withdrawn_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'section_id', 'status', 'due_on'], 'lec_homework_section_index');
            $table->index(['organization_id', 'unit_id', 'given_on'], 'lec_homework_unit_index');
            $table->index(['organization_id', 'posted_by'], 'lec_homework_poster_index');
            $table->unique(['organization_id', 'op_id'], 'lec_homework_op_unique');
        });

        Schema::create('lec_submissions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('homework_id');
            $table->ulid('student_id');
            $table->ulid('submitted_by');
            $table->text('body')->nullable();
            $table->timestamp('submitted_at');
            $table->boolean('is_late')->default(false);
            $table->string('status', 20)->default('submitted');
            $table->unsignedSmallInteger('marks')->nullable();
            $table->string('comment', 1000)->nullable();
            $table->ulid('checked_by')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'homework_id', 'student_id'], 'lec_submissions_student_unique');
            $table->index(['organization_id', 'homework_id', 'status'], 'lec_submissions_status_index');
            $table->unique(['organization_id', 'op_id'], 'lec_submissions_op_unique');
        });

        Schema::create('lec_homework_files', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('homework_id');
            // Null: the teacher's file of the homework; set: a student's file.
            $table->ulid('submission_id')->nullable();
            $table->string('name', 150);
            $table->string('mime', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->string('path', 300);
            $table->char('checksum', 64);
            $table->ulid('created_by');
            $table->timestamps();

            $table->index(['organization_id', 'homework_id', 'submission_id'], 'lec_homework_files_owner_index');
        });

        Schema::create('lec_live_classes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('session_id');
            $table->ulid('section_id');
            $table->ulid('subject_id');
            $table->ulid('teacher_id')->nullable();
            $table->ulid('posted_by');
            $table->string('title', 150);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('provider', 30);
            $table->string('join_url', 500);
            $table->string('meeting_code', 100)->nullable();
            $table->text('passcode')->nullable();
            $table->string('note', 1000)->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->ulid('cancelled_by')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'section_id', 'starts_at'], 'lec_live_section_index');
            $table->index(['organization_id', 'teacher_id', 'starts_at'], 'lec_live_teacher_index');
            $table->index(['organization_id', 'unit_id', 'starts_at'], 'lec_live_unit_index');
            $table->unique(['organization_id', 'op_id'], 'lec_live_op_unique');
        });

        Schema::create('lec_live_attendance', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('live_class_id');
            $table->ulid('student_id');
            $table->timestamp('joined_at')->nullable();
            // Null until the teacher marks it (joined alone shows as "joined").
            $table->string('status', 10)->nullable();
            $table->ulid('marked_by')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'live_class_id', 'student_id'], 'lec_live_attendance_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lec_live_attendance');
        Schema::dropIfExists('lec_live_classes');
        Schema::dropIfExists('lec_homework_files');
        Schema::dropIfExists('lec_submissions');
        Schema::dropIfExists('lec_homework');
    }
};
