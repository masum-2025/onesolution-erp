<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MF-7 part 2: inline checks (traffic light) and defects by severity.
 *
 * - fac_defect_types + severity: critical | major | minor (major by default).
 * - fac_inspections + stage_id (a QC-point stage of the style's stage
 *   template, kind "stage"), + criticals / majors / minors counted with the
 *   kinds' severity when written, + accept_minor (final: the most minors a
 *   passing sample may have). Older rows count all their defects as major,
 *   which gives the same results as before.
 * - fac_inline_checks: a round of an operator's (or an operation's) pieces
 *   checked on a line; green, yellow or red from the company's limits. A
 *   wrong one is voided with a reason, never deleted.
 * - fac_inline_defects: the defects of a kind found in a check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fac_defect_types', function (Blueprint $table) {
            $table->string('severity', 10)->default('major')->after('applies_to');
        });

        Schema::table('fac_inspections', function (Blueprint $table) {
            $table->ulid('stage_id')->nullable()->after('line_id');
            $table->unsignedInteger('criticals')->default(0)->after('defects');
            $table->unsignedInteger('majors')->default(0)->after('criticals');
            $table->unsignedInteger('minors')->default(0)->after('majors');
            $table->unsignedSmallInteger('accept_minor')->nullable()->after('accept');
        });
        DB::table('fac_inspections')->where('defects', '>', 0)->orderBy('id')->select(['id', 'defects'])
            ->chunkById(500, fn ($rows) => $rows->each(fn ($row) => DB::table('fac_inspections')->where('id', $row->id)->update(['majors' => $row->defects])));

        Schema::create('fac_inline_checks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('line_id');
            $table->ulid('order_id');
            $table->ulid('operation_id')->nullable();
            // An HRM employee (the operator), when HRM is on.
            $table->ulid('employee_id')->nullable();
            $table->date('checked_on');
            $table->unsignedSmallInteger('round');
            $table->unsignedSmallInteger('checked');
            $table->unsignedSmallInteger('defects')->default(0);
            // green | yellow | red, from the limits in force when written.
            $table->string('colour', 6);
            $table->string('note', 300)->nullable();
            $table->ulid('created_by');
            $table->timestamp('voided_at')->nullable();
            $table->ulid('voided_by')->nullable();
            $table->string('void_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'op_id'], 'fac_inline_op_unique');
            $table->index(['organization_id', 'line_id', 'checked_on'], 'fac_inline_line_day_index');
            $table->index(['organization_id', 'checked_on'], 'fac_inline_day_index');
        });

        Schema::create('fac_inline_defects', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('inline_check_id');
            $table->ulid('defect_type_id');
            $table->unsignedSmallInteger('count');
            $table->timestamps();

            $table->index(['organization_id', 'inline_check_id'], 'fac_inline_defects_check_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fac_inline_defects');
        Schema::dropIfExists('fac_inline_checks');
        Schema::table('fac_inspections', function (Blueprint $table) {
            $table->dropColumn(['stage_id', 'criticals', 'majors', 'minors', 'accept_minor']);
        });
        Schema::table('fac_defect_types', function (Blueprint $table) {
            $table->dropColumn('severity');
        });
    }
};
