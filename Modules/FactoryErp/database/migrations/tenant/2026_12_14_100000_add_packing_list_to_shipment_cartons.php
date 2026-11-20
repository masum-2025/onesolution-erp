<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-8 part 2: a shipment's cartons built from packing lists remember the
 * list they came from (null: typed by hand on the shipment). A carton of
 * an assorted list is one row per variant with the same carton number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fac_shipment_cartons', function (Blueprint $table) {
            $table->ulid('packing_list_id')->nullable()->after('order_id');
            // A second (third…) variant in the same carton: its weights and size are on the first row, so it adds pieces only.
            $table->boolean('shares_carton')->default(false)->after('packing_list_id');
        });
    }

    public function down(): void
    {
        Schema::table('fac_shipment_cartons', function (Blueprint $table) {
            $table->dropColumn(['packing_list_id', 'shares_carton']);
        });
    }
};
