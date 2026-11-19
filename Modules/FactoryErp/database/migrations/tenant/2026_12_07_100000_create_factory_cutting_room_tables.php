<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-5a: the cutting room for any cut-based industry (garments, leather,
 * furniture panels, sheet metal).
 *
 * - fac_markers + fac_marker_ratios: a cutting layout for an order: its
 *   length and width (thousandths of the material item's own unit), how
 *   well it uses the material, and how many pieces of each variant one ply
 *   gives (S:1 M:2 L:2 XL:1).
 * - fac_cuttings gets the marker, the plies, the material used and the table.
 * - fac_lay_rolls: the rolls (or sheets) a lay used: roll number (the
 *   Inventory batch number, when it has one), shade, width, length used,
 *   plies, end bit left.
 * - fac_bundles: a lay split into bundles of pieces of one variant and one
 *   shade, with a code to scan; voided with their lay, never deleted.
 * - fac_recuts: damaged pieces of a bundle cut again (they replace pieces,
 *   they do not add to what the order has cut).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fac_markers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('order_id');
            $table->string('code', 30);
            $table->ulid('item_id')->nullable();
            $table->unsignedBigInteger('length_milli');
            $table->unsignedBigInteger('width_milli')->nullable();
            $table->unsignedSmallInteger('efficiency_bp')->nullable();
            $table->unsignedInteger('pieces_per_ply');
            // active | retired
            $table->string('status', 10)->default('active');
            $table->string('note', 300)->nullable();
            $table->ulid('created_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'order_id', 'code'], 'fac_markers_code_unique');
        });

        Schema::create('fac_marker_ratios', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('marker_id');
            $table->string('variant_key', 191);
            $table->unsignedSmallInteger('ratio');
            $table->timestamps();

            $table->unique(['organization_id', 'marker_id', 'variant_key'], 'fac_marker_ratios_unique');
        });

        Schema::table('fac_cuttings', function (Blueprint $table) {
            $table->ulid('marker_id')->nullable()->after('order_id');
            $table->unsignedInteger('plies')->nullable()->after('lay_number');
            $table->unsignedBigInteger('used_milli')->nullable()->after('pieces');
            $table->string('table_no', 20)->nullable()->after('used_milli');
        });

        Schema::create('fac_lay_rolls', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('cutting_id');
            $table->ulid('order_id');
            $table->ulid('item_id')->nullable();
            $table->unsignedSmallInteger('position');
            $table->string('roll_no', 40)->nullable();
            $table->string('shade', 20)->nullable();
            $table->unsignedBigInteger('width_milli')->nullable();
            $table->unsignedBigInteger('used_milli');
            $table->unsignedInteger('plies');
            $table->unsignedBigInteger('end_bit_milli')->default(0);
            $table->timestamps();

            $table->index(['organization_id', 'cutting_id'], 'fac_lay_rolls_cutting_index');
        });

        Schema::create('fac_bundles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('cutting_id');
            $table->ulid('order_id');
            $table->unsignedInteger('number');
            $table->string('code', 60);
            $table->string('variant_key', 191);
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('ply_from')->nullable();
            $table->unsignedInteger('ply_to')->nullable();
            $table->string('shade', 20)->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'fac_bundles_code_unique');
            $table->unique(['organization_id', 'order_id', 'number'], 'fac_bundles_number_unique');
            $table->index(['organization_id', 'cutting_id'], 'fac_bundles_cutting_index');
        });

        Schema::create('fac_recuts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('bundle_id');
            $table->ulid('order_id');
            $table->unsignedInteger('quantity');
            $table->string('reason', 300);
            $table->date('cut_on');
            $table->ulid('created_by');
            $table->string('op_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'op_id'], 'fac_recuts_op_unique');
            $table->index(['organization_id', 'order_id'], 'fac_recuts_order_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fac_recuts');
        Schema::dropIfExists('fac_bundles');
        Schema::dropIfExists('fac_lay_rolls');
        Schema::table('fac_cuttings', function (Blueprint $table) {
            $table->dropColumn(['marker_id', 'plies', 'used_milli', 'table_no']);
        });
        Schema::dropIfExists('fac_marker_ratios');
        Schema::dropIfExists('fac_markers');
    }
};
