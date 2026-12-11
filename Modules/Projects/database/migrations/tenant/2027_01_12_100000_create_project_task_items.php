<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PJ-1: a checklist inside a task (the small steps of it).
 *
 * - prj_task_items: the task's items in order; ticked off with who and when.
 *   Each carries a version (an offline tick may meet a newer change) and an
 *   op_id (an item made offline and sent twice is one item).
 * - prj_tasks.items_total / items_done: the "3/5" on the task card, kept by
 *   the module so the board needs no count per task.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prj_task_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->foreignUlid('task_id')->constrained('prj_tasks')->cascadeOnDelete();
            $table->string('title', 200);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamp('done_at')->nullable();
            $table->ulid('done_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->ulid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['task_id', 'sort_order']);
            $table->unique(['task_id', 'op_id']);
        });

        Schema::table('prj_tasks', function (Blueprint $table) {
            $table->unsignedSmallInteger('items_total')->default(0);
            $table->unsignedSmallInteger('items_done')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('prj_tasks', function (Blueprint $table) {
            $table->dropColumn(['items_total', 'items_done']);
        });
        Schema::dropIfExists('prj_task_items');
    }
};
