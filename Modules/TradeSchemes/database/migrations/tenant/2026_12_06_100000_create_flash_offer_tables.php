<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DL-5a-1: flash offers (in the client's database).
 *
 * A flash offer is a scheme (slab discount or free goods) marked is_flash,
 * open from a time to a time (UTC; starts_on / ends_on keep the days for
 * lists), with a total quantity set aside and a most per dealer (milli).
 *
 * - ts_flash_claims: a dealer's claim on an offer: the quantity held for it
 *   until hold_until; what deliveries used of it. held → used (all of it
 *   delivered) / released (by staff) / expired (not ordered in time). What
 *   an offer has given away = held claims in full + the used part of the rest.
 * - ts_flash_claim_uses: never changed or removed: what each delivery used of
 *   a claim; the same delivery is never counted twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ts_schemes', function (Blueprint $table) {
            $table->boolean('is_flash')->default(false);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->bigInteger('total_cap_milli')->nullable();
            $table->bigInteger('dealer_cap_milli')->nullable();
        });

        Schema::create('ts_flash_claims', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('scheme_id');
            $table->ulid('dealer_id');
            $table->bigInteger('quantity_milli');
            $table->bigInteger('used_milli')->default(0);
            $table->string('status', 20);
            $table->timestamp('hold_until');
            $table->ulid('claimed_by');
            $table->string('via', 10);
            $table->ulid('released_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'scheme_id', 'status']);
            $table->index(['organization_id', 'dealer_id', 'status']);
            $table->index(['organization_id', 'status', 'hold_until']);
        });

        Schema::create('ts_flash_claim_uses', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('claim_id');
            $table->ulid('delivery_id');
            $table->bigInteger('quantity_milli');
            $table->timestamp('created_at')->nullable();

            $table->unique(['claim_id', 'delivery_id']);
            $table->index(['organization_id', 'delivery_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ts_flash_claim_uses');
        Schema::dropIfExists('ts_flash_claims');
        Schema::table('ts_schemes', function (Blueprint $table) {
            $table->dropColumn(['is_flash', 'starts_at', 'ends_at', 'total_cap_milli', 'dealer_cap_milli']);
        });
    }
};
