<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DL-4a-1: trade schemes part 1 (in the client's database).
 *
 * organization_id is the company on every table; unit_id the unit a record
 * belongs to (approval is checked there). Dealers, tiers and territories are
 * Dealer network's, items and categories Inventory's, orders and deliveries
 * Dealer sales': only their ids are kept here. Money is integer minor units
 * with its currency; quantities are thousandths (milli).
 *
 * - ts_schemes: a scheme for every dealer, a tier and / or a territory (and below), or one dealer, from a date to a date;
 *   kind slab_discount (% off), free_goods, cash_back (% paid later) or combo (every listed item, each its least quantity);
 *   measured on the qualifying lines of an order by quantity or value; may draw from a budget.
 *   draft → pending (sent for approval) → active → ended; sent back = rejected (editable again).
 * - ts_scheme_items: the items or categories that count (none = every item); for a combo the least quantity of each.
 * - ts_scheme_slabs: from a threshold (quantity milli or value minor) the reward: discount_bp, cash_back_bp or a free item
 *   and quantity (repeated for each full threshold when "repeat" is on). The highest slab reached applies.
 * - ts_budgets: trade money for a territory and / or a category (brand) for a period.
 * - ts_accruals: never changed or removed: what each scheme cost on each delivery (discount, free goods, cash-back owed).
 * - ts_sequences: running scheme numbers per year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ts_budgets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->json('name');
            $table->ulid('territory_id')->nullable();
            $table->ulid('category_id')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 20);
            $table->string('note', 500)->nullable();
            $table->ulid('created_by');
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'status', 'starts_on']);
        });

        Schema::create('ts_schemes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 30);
            $table->json('name');
            $table->string('kind', 20);
            $table->string('basis', 10);
            $table->char('currency', 3);
            $table->ulid('tier_id')->nullable();
            $table->ulid('territory_id')->nullable();
            $table->ulid('dealer_id')->nullable();
            $table->ulid('budget_id')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 20);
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
            $table->index(['organization_id', 'budget_id']);
        });

        Schema::create('ts_scheme_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('scheme_id');
            $table->ulid('item_id')->nullable();
            $table->ulid('category_id')->nullable();
            $table->bigInteger('min_quantity_milli')->default(0);
            $table->timestamps();

            $table->index(['organization_id', 'scheme_id']);
        });

        Schema::create('ts_scheme_slabs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('scheme_id');
            $table->bigInteger('threshold');
            $table->unsignedInteger('discount_bp')->nullable();
            $table->unsignedInteger('cash_back_bp')->nullable();
            $table->ulid('free_item_id')->nullable();
            $table->bigInteger('free_quantity_milli')->nullable();
            $table->boolean('repeat')->default(false);
            $table->timestamps();

            $table->unique(['scheme_id', 'threshold']);
        });

        Schema::create('ts_accruals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('scheme_id');
            $table->ulid('budget_id')->nullable();
            $table->ulid('dealer_id');
            $table->string('source_type', 20);
            $table->ulid('source_id');
            $table->string('kind', 20);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('accrued_on');
            $table->timestamp('created_at')->nullable();

            $table->unique(['scheme_id', 'source_type', 'source_id', 'kind']);
            $table->index(['organization_id', 'budget_id']);
            $table->index(['organization_id', 'dealer_id', 'accrued_on']);
        });

        Schema::create('ts_sequences', function (Blueprint $table) {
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
        foreach (['ts_sequences', 'ts_accruals', 'ts_scheme_slabs', 'ts_scheme_items', 'ts_schemes', 'ts_budgets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
