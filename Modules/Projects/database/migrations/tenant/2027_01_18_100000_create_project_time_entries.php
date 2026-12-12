<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PJ-6: timesheets.
 *
 * - prj_time_entries: time a person worked on a project (a task of it, or
 *   the project as a whole) on one day, in minutes. Draft, submitted (the
 *   person's week sent for approval), approved (locked), or returned (sent
 *   back with a note, to change and send again). Billable approved time can
 *   be billed once: the invoice's id is kept and the entry never changes
 *   again. A version for offline changes, an op_id so one made offline and
 *   sent twice is made once.
 * - prj_projects.hourly_rate_minor: the project's price of one billable
 *   hour, in minor units of the company's currency (none: not billed by hour).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prj_time_entries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->foreignUlid('project_id')->constrained('prj_projects')->cascadeOnDelete();
            $table->ulid('task_id')->nullable()->index();
            $table->ulid('user_id');
            $table->date('worked_on');
            $table->unsignedSmallInteger('minutes');
            $table->string('note', 500)->nullable();
            $table->boolean('billable')->default(true);
            $table->string('status', 16)->default('draft');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->ulid('decided_by')->nullable();
            $table->string('return_note', 500)->nullable();
            $table->ulid('invoice_id')->nullable();
            $table->timestamp('billed_at')->nullable();
            $table->ulid('billed_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->ulid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['user_id', 'worked_on']);
            $table->index(['project_id', 'status']);
            $table->unique(['project_id', 'op_id']);
        });

        Schema::table('prj_projects', function (Blueprint $table) {
            $table->unsignedBigInteger('hourly_rate_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('prj_projects', function (Blueprint $table) {
            $table->dropColumn('hourly_rate_minor');
        });
        Schema::dropIfExists('prj_time_entries');
    }
};
