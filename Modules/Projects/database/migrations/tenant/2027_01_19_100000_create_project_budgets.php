<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PJ-7: budget against actual cost.
 *
 * - prj_budget_lines: what a project may cost, by category (labour,
 *   materials, expenses, other, or a name typed by the company), in minor
 *   units of the company's currency. A version for offline changes, an op_id
 *   so a line added offline and sent twice is added once.
 * - prj_cost_rates: what one hour of a person costs the company (typed here,
 *   never read from salaries), from a day on; old time keeps the rate it was
 *   worked at. Kept at the company (organization_id is the company).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prj_budget_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->foreignUlid('project_id')->constrained('prj_projects')->cascadeOnDelete();
            $table->string('category', 40);
            $table->string('note', 300)->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('op_id', 64)->nullable();
            $table->ulid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['project_id', 'op_id']);
        });

        Schema::create('prj_cost_rates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('user_id');
            $table->date('valid_from');
            $table->unsignedBigInteger('rate_minor');
            $table->char('currency', 3);
            $table->ulid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['organization_id', 'user_id', 'valid_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prj_cost_rates');
        Schema::dropIfExists('prj_budget_lines');
    }
};
