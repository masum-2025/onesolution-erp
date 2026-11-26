<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DL-2a: dealer sales part 2 (in the client's database): primary orders,
 * deliveries and returns / damage claims.
 *
 * organization_id is the company; unit_id the unit a record belongs to (the
 * dealer's). Dealers are Dealer network's, items and warehouses Inventory's,
 * invoices, credit notes and journals Accounting's: only their ids are kept.
 * Quantities are thousandths of the item's unit; money integer minor units.
 *
 * - ds_orders: a dealer's order to the company, from one warehouse (depot): draft → submitted → confirmed (or pending_approval
 *   when over the credit limit, then confirmed / rejected) → partly_delivered → delivered; cancelled before anything is delivered.
 * - ds_order_lines: per item the quantity, the dealer's price fixed when it was sent (and the price list it came from) and how much is delivered.
 * - ds_deliveries / ds_delivery_lines: goods sent against an order, never changed or removed; their cost from Inventory,
 *   the draft invoice and the cost of sales journal in Accounting.
 * - ds_returns / ds_return_lines: goods coming back (return: into stock) or claimed as damaged (damage: not into stock),
 *   against one delivery: pending → approved (credit note) / rejected. Lines never change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ds_orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 30);
            $table->ulid('dealer_id');
            $table->ulid('warehouse_id');
            $table->char('currency', 3);
            $table->date('order_on');
            $table->string('status', 20);
            $table->bigInteger('total_minor')->default(0);
            // what the credit check said when it was sent: ok / warn, and by how much it went over
            $table->string('credit_result', 10)->nullable();
            $table->bigInteger('credit_short_minor')->default(0);
            $table->string('note', 500)->nullable();
            $table->ulid('created_by');
            $table->ulid('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->ulid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('status_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'dealer_id', 'status']);
            $table->index(['organization_id', 'status', 'order_on']);
        });

        Schema::create('ds_order_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('order_id');
            $table->ulid('item_id');
            $table->bigInteger('quantity_milli');
            $table->bigInteger('list_price_minor')->default(0);
            $table->bigInteger('unit_price_minor')->default(0);
            $table->bigInteger('amount_minor')->default(0);
            $table->ulid('price_list_id')->nullable();
            $table->bigInteger('delivered_milli')->default(0);
            $table->timestamps();

            $table->unique(['order_id', 'item_id']);
            $table->index(['organization_id', 'item_id']);
        });

        Schema::create('ds_deliveries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 30);
            $table->ulid('order_id');
            $table->ulid('dealer_id');
            $table->ulid('warehouse_id');
            $table->date('delivered_on');
            $table->char('currency', 3);
            $table->bigInteger('value_minor');
            $table->bigInteger('cost_minor')->default(0);
            $table->ulid('invoice_id')->nullable();
            $table->ulid('journal_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->ulid('delivered_by');
            $table->string('op_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'order_id']);
            $table->index(['organization_id', 'dealer_id', 'delivered_on']);
        });

        Schema::create('ds_delivery_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('delivery_id');
            $table->ulid('order_line_id');
            $table->ulid('item_id');
            $table->bigInteger('quantity_milli');
            $table->bigInteger('unit_price_minor');
            $table->bigInteger('amount_minor');
            $table->bigInteger('cost_minor')->default(0);
            $table->timestamps();

            $table->index(['organization_id', 'delivery_id']);
            $table->index(['organization_id', 'item_id']);
        });

        Schema::create('ds_returns', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 30);
            $table->ulid('dealer_id');
            $table->ulid('delivery_id');
            // return (back into stock) or damage (a claim; nothing comes back)
            $table->string('kind', 10);
            $table->string('status', 20);
            $table->string('reason', 300);
            $table->char('currency', 3);
            $table->bigInteger('value_minor');
            $table->bigInteger('cost_minor')->default(0);
            $table->ulid('credit_note_id')->nullable();
            $table->ulid('journal_id')->nullable();
            $table->ulid('requested_by');
            $table->ulid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'delivery_id']);
            $table->index(['organization_id', 'status', 'created_at']);
            $table->index(['organization_id', 'dealer_id', 'created_at']);
        });

        Schema::create('ds_return_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('return_id');
            $table->ulid('delivery_line_id');
            $table->ulid('item_id');
            $table->bigInteger('quantity_milli');
            $table->bigInteger('unit_price_minor');
            $table->bigInteger('amount_minor');
            $table->timestamps();

            $table->index(['organization_id', 'return_id']);
            $table->index(['organization_id', 'delivery_line_id']);
        });
    }

    public function down(): void
    {
        foreach (['ds_return_lines', 'ds_returns', 'ds_delivery_lines', 'ds_deliveries', 'ds_order_lines', 'ds_orders'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
