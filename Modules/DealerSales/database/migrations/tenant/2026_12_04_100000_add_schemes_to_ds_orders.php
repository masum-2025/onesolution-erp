<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DL-4a-1: trade schemes on dealer orders (in the client's database).
 *
 * The schemes themselves are Trade schemes' (asked through the SchemeSource
 * contract); an order only keeps what they gave when it was priced:
 *
 * - ds_order_lines.scheme_discount_minor: scheme discount per unit (dealer price = unit price + this);
 *   on a free line it is the dealer price of the free item (the unit price is 0).
 * - ds_order_lines.is_free: goods given free by a scheme (an item can be on an order once paid and once free).
 * - ds_order_lines.schemes: per scheme what it gives per unit: [{id, kind: discount|free|cash_back, minor}].
 * - ds_orders.schemes: the schemes that applied (number, name, cost, over budget) and those left out (with why).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ds_order_lines', function (Blueprint $table) {
            $table->bigInteger('scheme_discount_minor')->default(0)->after('unit_price_minor');
            $table->boolean('is_free')->default(false)->after('scheme_discount_minor');
            $table->json('schemes')->nullable()->after('is_free');
        });
        Schema::table('ds_order_lines', function (Blueprint $table) {
            $table->dropUnique(['order_id', 'item_id']);
            $table->unique(['order_id', 'item_id', 'is_free']);
        });
        Schema::table('ds_orders', function (Blueprint $table) {
            $table->json('schemes')->nullable()->after('total_minor');
        });
    }

    public function down(): void
    {
        Schema::table('ds_orders', function (Blueprint $table) {
            $table->dropColumn('schemes');
        });
        Schema::table('ds_order_lines', function (Blueprint $table) {
            $table->dropUnique(['order_id', 'item_id', 'is_free']);
        });
        Schema::table('ds_order_lines', function (Blueprint $table) {
            $table->dropColumn(['scheme_discount_minor', 'is_free', 'schemes']);
            $table->unique(['order_id', 'item_id']);
        });
    }
};
