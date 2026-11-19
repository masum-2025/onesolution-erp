<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-6a: the shop floor for any factory.
 *
 * - fac_stage_moves: pieces that finished a stage of the order's stage
 *   template (good and rejects per variant), for stages that no other step
 *   reports into (wash, print, assemble …). Cut, sew and receive keep their
 *   own records, so nothing is counted twice. Voided with a reason, never
 *   deleted.
 * - fac_bundles gets the last stage it passed; fac_bundle_moves keeps the
 *   bundle's trail (which stage, when, who, and the entry it wrote).
 * - fac_downtime_reasons + fac_downtimes: time a line stood still (machine,
 *   power, no input …); efficiency leaves it out of the available minutes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fac_stage_moves', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('order_id');
            $table->ulid('stage_id');
            $table->ulid('line_id')->nullable();
            $table->string('variant_key', 191);
            $table->unsignedInteger('good');
            $table->unsignedInteger('rejects')->default(0);
            // A bundle that skipped this stage passed its pieces through untouched.
            $table->boolean('skipped')->default(false);
            $table->date('worked_on');
            $table->unsignedTinyInteger('hour')->nullable();
            $table->ulid('created_by');
            $table->timestamp('voided_at')->nullable();
            $table->ulid('voided_by')->nullable();
            $table->string('void_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'op_id'], 'fac_stage_moves_op_unique');
            $table->index(['organization_id', 'order_id', 'stage_id'], 'fac_stage_moves_order_index');
            $table->index(['organization_id', 'unit_id', 'worked_on'], 'fac_stage_moves_day_index');
        });

        Schema::table('fac_bundles', function (Blueprint $table) {
            $table->ulid('stage_id')->nullable()->after('shade');
            $table->timestamp('moved_at')->nullable()->after('stage_id');
        });

        Schema::create('fac_bundle_moves', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('bundle_id');
            $table->ulid('order_id');
            $table->ulid('stage_id');
            $table->ulid('from_stage_id')->nullable();
            $table->ulid('line_id')->nullable();
            $table->unsignedInteger('good');
            $table->unsignedInteger('rejects')->default(0);
            // What the scan wrote: a stage move, a sewing output, or nothing (the stage counts elsewhere).
            $table->ulid('stage_move_id')->nullable();
            $table->ulid('output_id')->nullable();
            $table->ulid('created_by');
            $table->string('op_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'op_id'], 'fac_bundle_moves_op_unique');
            $table->unique(['organization_id', 'bundle_id', 'stage_id'], 'fac_bundle_moves_stage_unique');
            $table->index(['organization_id', 'order_id'], 'fac_bundle_moves_order_index');
        });

        Schema::create('fac_downtime_reasons', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 30);
            $table->json('name');
            // machine | material | power | quality | planning | other
            $table->string('category', 20);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'fac_downtime_reasons_code_unique');
        });

        Schema::create('fac_downtimes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('line_id');
            $table->ulid('reason_id');
            $table->date('worked_on');
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('minutes')->nullable();
            $table->string('machine_ref', 60)->nullable();
            $table->string('note', 300)->nullable();
            $table->ulid('created_by');
            $table->ulid('ended_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->ulid('voided_by')->nullable();
            $table->string('void_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'op_id'], 'fac_downtimes_op_unique');
            $table->index(['organization_id', 'unit_id', 'worked_on'], 'fac_downtimes_day_index');
            $table->index(['organization_id', 'line_id', 'worked_on'], 'fac_downtimes_line_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fac_downtimes');
        Schema::dropIfExists('fac_downtime_reasons');
        Schema::dropIfExists('fac_bundle_moves');
        Schema::table('fac_bundles', fn (Blueprint $table) => $table->dropColumn(['stage_id', 'moved_at']));
        Schema::dropIfExists('fac_stage_moves');
    }
};
