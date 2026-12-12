<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PJ-3: a project's milestones and milestone billing.
 *
 * - prj_milestones: a point of the project (title, due day) with a share of
 *   the price in minor units and the company's currency. Open, done, or
 *   billed: billing makes a draft invoice in Accounting and keeps its id
 *   here; a billed milestone no longer changes (the money is Accounting's).
 *   A version for offline changes, an op_id so one made offline and sent
 *   twice is made once.
 * - prj_tasks.milestone_id: the milestone a task belongs to (optional);
 *   progress = its done tasks / all its tasks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prj_milestones', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->foreignUlid('project_id')->constrained('prj_projects')->cascadeOnDelete();
            $table->string('title', 200);
            $table->date('due_on')->nullable();
            $table->unsignedBigInteger('amount_minor')->default(0);
            $table->char('currency_code', 3);
            $table->string('status', 16)->default('open');
            $table->timestamp('done_at')->nullable();
            $table->ulid('done_by')->nullable();
            $table->ulid('invoice_id')->nullable();
            $table->timestamp('billed_at')->nullable();
            $table->ulid('billed_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->ulid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['project_id', 'due_on']);
            $table->unique(['project_id', 'op_id']);
        });

        Schema::table('prj_tasks', function (Blueprint $table) {
            $table->ulid('milestone_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('prj_tasks', function (Blueprint $table) {
            $table->dropIndex(['milestone_id']);
            $table->dropColumn('milestone_id');
        });
        Schema::dropIfExists('prj_milestones');
    }
};
