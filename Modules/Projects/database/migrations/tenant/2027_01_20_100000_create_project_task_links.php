<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PJ-8: the Gantt chart and task links.
 *
 * - prj_tasks.starts_on: the day a task starts (its bar on the chart runs
 *   from here to due_on); empty: a one-day bar on its due day.
 * - prj_task_links: "this task starts after that one finishes"
 *   (finish_to_start, the only type for now). Both tasks are of the same
 *   project; a link that would close a circle is refused by the module.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prj_tasks', function (Blueprint $table) {
            $table->date('starts_on')->nullable();
        });

        Schema::create('prj_task_links', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->foreignUlid('project_id')->constrained('prj_projects')->cascadeOnDelete();
            $table->foreignUlid('from_task_id')->constrained('prj_tasks')->cascadeOnDelete();
            $table->foreignUlid('to_task_id')->constrained('prj_tasks')->cascadeOnDelete();
            $table->string('type', 20)->default('finish_to_start');
            $table->ulid('created_by')->nullable();
            $table->timestamps();
            $table->unique(['from_task_id', 'to_task_id']);
            $table->index(['project_id', 'to_task_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prj_task_links');
        Schema::table('prj_tasks', function (Blueprint $table) {
            $table->dropColumn('starts_on');
        });
    }
};
