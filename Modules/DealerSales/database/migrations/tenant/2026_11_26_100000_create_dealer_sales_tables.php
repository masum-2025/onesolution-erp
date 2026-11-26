<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DL-1a: dealer sales part 1 (in the client's database).
 *
 * organization_id is the company on every table; unit_id the unit a record
 * belongs to (approval is checked there). Dealers, tiers and territories are
 * Dealer network's, items Inventory's: only their ids are kept here. Money
 * is integer minor units with its currency.
 *
 * - ds_price_lists: a price list for every dealer, a tier, a territory (and everything below it), a tier in a territory, or one dealer; from a date, maybe to a date;
 *   draft → pending (sent for approval) → active → archived; sent back = rejected (editable again). A copy of an active list replaces it once approved.
 * - ds_price_list_lines: per item the list (trade) price, the dealer's price and the retail price (MRP) if there is one.
 * - ds_credit_profiles: one per dealer once its credit was set: limit, credit days (null = the rule's), hold with its reason.
 * - ds_credit_requests: every change of limit, days or hold, as asked and as decided. Raising the limit, more days and lifting a hold
 *   wait for someone else's approval; lowering and putting on hold take effect at once (recorded as approved).
 * - ds_deposits: security deposits, never changed or removed: received (+), refunded (−), forfeited (−), and a reversal that undoes one entry.
 * - ds_sequences: running price list numbers per year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ds_price_lists', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 30);
            $table->json('name');
            $table->char('currency', 3);
            // who it is for: none = every dealer; a tier and / or a territory; or one dealer (alone)
            $table->ulid('tier_id')->nullable();
            $table->ulid('territory_id')->nullable();
            $table->ulid('dealer_id')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('status', 20);
            // a copy of an active list: approving it archives that one
            $table->ulid('replaces_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->ulid('created_by');
            $table->ulid('submitted_by')->nullable();
            $table->ulid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('status_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'status', 'starts_on']);
        });

        Schema::create('ds_price_list_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('price_list_id');
            $table->ulid('item_id');
            $table->bigInteger('list_price_minor');
            $table->bigInteger('dealer_price_minor');
            $table->bigInteger('retail_price_minor')->nullable();
            $table->timestamps();

            $table->unique(['price_list_id', 'item_id']);
            $table->index(['organization_id', 'item_id']);
        });

        Schema::create('ds_credit_profiles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('dealer_id');
            $table->bigInteger('limit_minor')->default(0);
            $table->char('currency', 3);
            $table->unsignedSmallInteger('credit_days')->nullable();
            $table->boolean('on_hold')->default(false);
            $table->string('hold_reason', 300)->nullable();
            $table->ulid('held_by')->nullable();
            $table->timestamp('held_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'dealer_id']);
        });

        Schema::create('ds_credit_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('dealer_id');
            // terms (limit and / or days), hold, release
            $table->string('kind', 20);
            $table->bigInteger('old_limit_minor')->nullable();
            $table->bigInteger('new_limit_minor')->nullable();
            $table->unsignedSmallInteger('old_credit_days')->nullable();
            $table->unsignedSmallInteger('new_credit_days')->nullable();
            $table->char('currency', 3);
            $table->string('reason', 300);
            // pending → approved / rejected / cancelled
            $table->string('status', 20);
            $table->ulid('requested_by');
            $table->ulid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'dealer_id', 'created_at']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('ds_deposits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('dealer_id');
            // received, refunded, forfeited, reversal
            $table->string('kind', 20);
            // signed: received +, refunded and forfeited −, a reversal the opposite of the entry it undoes
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('method', 20)->nullable();
            $table->string('reference', 100)->nullable();
            $table->date('entry_on');
            $table->ulid('reverses_id')->nullable();
            $table->string('note', 300)->nullable();
            $table->ulid('recorded_by');
            $table->string('op_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'op_id']);
            $table->unique(['organization_id', 'reverses_id']);
            $table->index(['organization_id', 'dealer_id', 'entry_on']);
        });

        Schema::create('ds_sequences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('kind', 20);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('next');

            $table->unique(['organization_id', 'kind', 'year']);
        });
    }

    public function down(): void
    {
        foreach (['ds_sequences', 'ds_deposits', 'ds_credit_requests', 'ds_credit_profiles', 'ds_price_list_lines', 'ds_price_lists'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
