<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-7 part 1: incoming inspection (fabric, trims, any material) for any factory.
 *
 * - fac_defect_types + applies_to: where a kind of defect is counted
 *   (incoming material, sewing / the floor, or both).
 * - fac_incoming_inspections: a lot of one Inventory item from a supplier
 *   (an Accounting vendor), optionally a Procurement goods receipt. Checked
 *   by the 4-point system (roll goods), by an AQL sample (trims) or by eye;
 *   pass or fail, then a decision (accept, reject, hold, use with deviation).
 *   A wrong one is voided with a reason, never deleted.
 * - fac_incoming_rolls: the rolls looked at in a 4-point inspection, with
 *   points per 100 square yards or metres (×100) worked out on the server.
 * - fac_incoming_defects: defects of a kind found (per roll for 4-point).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fac_defect_types', function (Blueprint $table) {
            // incoming | sewing | all
            $table->string('applies_to', 10)->default('all')->after('code');
        });

        Schema::create('fac_incoming_inspections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 30);
            $table->ulid('item_id');
            $table->ulid('supplier_party_id')->nullable();
            // A Procurement goods receipt (read through its public service), with its number kept for showing.
            $table->ulid('receipt_id')->nullable();
            $table->string('receipt_number', 40)->nullable();
            $table->string('lot_no', 60)->nullable();
            // four_point | aql | visual
            $table->string('method', 12);
            // 4-point: sq_yd (width inches, length yards) | sq_m (width cm, length metres)
            $table->string('basis', 6)->nullable();
            $table->date('inspected_on');
            // Rolls (4-point) or pieces (AQL, visual) in the lot.
            $table->unsignedInteger('lot_size');
            // Rolls looked at (4-point) or the AQL sample.
            $table->unsignedInteger('sample');
            $table->string('aql', 5)->nullable();
            $table->unsignedSmallInteger('accept')->nullable();
            // The points limit per 100 area units used (4-point).
            $table->unsignedSmallInteger('points_max')->nullable();
            $table->unsignedInteger('defects')->default(0);
            $table->unsignedInteger('points')->default(0);
            // Points per 100 area units of all rolls together, ×100.
            $table->unsignedInteger('points_per_100_bp')->nullable();
            // pass | fail
            $table->string('result', 10);
            // accept | reject | hold | deviation (null: not decided yet)
            $table->string('decision', 10)->nullable();
            $table->ulid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->string('note', 300)->nullable();
            $table->ulid('created_by');
            $table->timestamp('voided_at')->nullable();
            $table->ulid('voided_by')->nullable();
            $table->string('void_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'fac_incoming_number_unique');
            $table->unique(['organization_id', 'op_id'], 'fac_incoming_op_unique');
            $table->index(['organization_id', 'inspected_on'], 'fac_incoming_day_index');
            $table->index(['organization_id', 'item_id'], 'fac_incoming_item_index');
            $table->index(['organization_id', 'supplier_party_id'], 'fac_incoming_supplier_index');
        });

        Schema::create('fac_incoming_rolls', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('inspection_id');
            $table->ulid('item_id');
            $table->unsignedSmallInteger('position');
            $table->string('roll_no', 40);
            $table->string('shade', 20)->nullable();
            // In the inspection's basis unit ×1000 (inches or cm; yards or metres).
            $table->unsignedBigInteger('width_milli');
            $table->unsignedBigInteger('length_milli');
            $table->unsignedInteger('points')->default(0);
            $table->unsignedInteger('points_per_100_bp');
            // pass | fail
            $table->string('result', 10);
            $table->timestamps();

            $table->index(['organization_id', 'inspection_id'], 'fac_incoming_rolls_inspection_index');
            $table->index(['organization_id', 'item_id', 'roll_no'], 'fac_incoming_rolls_roll_index');
        });

        Schema::create('fac_incoming_defects', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('inspection_id');
            $table->ulid('roll_id')->nullable();
            $table->ulid('defect_type_id');
            $table->unsignedInteger('count');
            // 4-point: the points these defects gave (1–4 each).
            $table->unsignedInteger('points')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'inspection_id'], 'fac_incoming_defects_inspection_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fac_incoming_defects');
        Schema::dropIfExists('fac_incoming_rolls');
        Schema::dropIfExists('fac_incoming_inspections');
        Schema::table('fac_defect_types', function (Blueprint $table) {
            $table->dropColumn('applies_to');
        });
    }
};
