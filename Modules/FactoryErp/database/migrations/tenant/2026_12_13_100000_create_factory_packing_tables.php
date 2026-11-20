<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-8 part 1: finishing and packing.
 *
 * - fac_carton_types: the boxes a company packs in (outer size in mm, the
 *   empty box's weight in grams, at most how many pieces fit).
 * - fac_packing_lists: an order's packing list: solid (one variant per
 *   carton), ratio (the same mix in every carton) or assorted (cartons by
 *   hand). draft → confirmed → shipped, or cancelled. Totals are worked
 *   out by the server; never deleted.
 * - fac_packing_cartons: one row per carton (its own code for the label
 *   barcode and the pack scan), weights in grams.
 * - fac_packing_carton_lines: what is in a carton, variant by variant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fac_carton_types', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 20);
            $table->string('name', 80);
            $table->unsignedSmallInteger('length_mm');
            $table->unsignedSmallInteger('width_mm');
            $table->unsignedSmallInteger('height_mm');
            $table->unsignedInteger('tare_grams')->default(0);
            $table->unsignedInteger('max_pieces')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'fac_carton_types_code_unique');
        });

        Schema::create('fac_packing_lists', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('order_id');
            $table->string('number', 30);
            // solid | ratio | assorted
            $table->string('method', 10);
            $table->ulid('carton_type_id')->nullable();
            $table->unsignedInteger('net_grams_each')->default(0);
            // draft | confirmed | shipped | cancelled
            $table->string('status', 10)->default('draft');
            $table->ulid('shipment_id')->nullable();
            $table->unsignedInteger('cartons')->default(0);
            $table->unsignedInteger('pieces')->default(0);
            $table->unsignedBigInteger('net_grams')->default(0);
            $table->unsignedBigInteger('gross_grams')->default(0);
            $table->unsignedBigInteger('volume_cm3')->default(0);
            $table->string('note', 500)->nullable();
            $table->ulid('created_by');
            $table->timestamp('confirmed_at')->nullable();
            $table->ulid('confirmed_by')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'fac_packing_lists_number_unique');
            $table->unique(['organization_id', 'op_id'], 'fac_packing_lists_op_unique');
            $table->index(['organization_id', 'order_id', 'status'], 'fac_packing_lists_order_index');
            $table->index(['organization_id', 'unit_id', 'status'], 'fac_packing_lists_unit_index');
        });

        Schema::create('fac_packing_cartons', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('packing_list_id');
            $table->unsignedInteger('carton_no');
            $table->string('code', 48);
            $table->unsignedInteger('pieces');
            $table->unsignedInteger('net_grams')->default(0);
            $table->unsignedInteger('gross_grams')->default(0);
            $table->string('pallet_no', 20)->nullable();
            // planned | packed | loaded
            $table->string('status', 10)->default('planned');
            $table->timestamp('packed_at')->nullable();
            $table->ulid('packed_by')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'fac_packing_cartons_code_unique');
            $table->unique(['organization_id', 'packing_list_id', 'carton_no'], 'fac_packing_cartons_no_unique');
        });

        Schema::create('fac_packing_carton_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('packing_list_id');
            $table->ulid('carton_id');
            $table->string('variant_key', 191);
            $table->unsignedInteger('pieces');
            $table->timestamps();

            $table->index(['organization_id', 'packing_list_id'], 'fac_packing_carton_lines_list_index');
            $table->index(['organization_id', 'carton_id'], 'fac_packing_carton_lines_carton_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fac_packing_carton_lines');
        Schema::dropIfExists('fac_packing_cartons');
        Schema::dropIfExists('fac_packing_lists');
        Schema::dropIfExists('fac_carton_types');
    }
};
