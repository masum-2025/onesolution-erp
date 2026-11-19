<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-1a: what a company buys (in the client's database).
 *
 * organization_id is the company on every table; unit_id is the branch or
 * department a record belongs to (permissions and rules are taken there).
 * Suppliers are Accounting's vendors (party_id), items and warehouses are
 * Inventory's: only their ids are kept here, never a copy. Quantities are
 * integer thousandths (quantity_milli); money integer minor units of the
 * company's currency.
 *
 * - pro_requisitions (+ lines): what a department asks for, approved first.
 * - pro_rfqs, pro_quotes (+ lines): suppliers' prices to compare; one is awarded.
 * - pro_orders (+ lines): purchase orders, approved above a limit, received in parts.
 * - pro_receipts (+ lines): each delivery, linked to the Inventory receipt it posted.
 * - pro_supplier_profiles: the approved supplier list and notes per vendor.
 * - pro_sequences: running numbers per kind and year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pro_requisitions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 40)->nullable();
            // draft, submitted, approved, rejected, ordered, closed, cancelled
            $table->string('status', 20);
            $table->date('needed_by')->nullable();
            $table->string('purpose', 300)->nullable();
            // Who asked from another module (merchandising: an order); null = a person.
            $table->string('source_module', 40)->nullable();
            $table->string('source_type', 40)->nullable();
            $table->ulid('source_id')->nullable();
            $table->ulid('requested_by')->nullable();
            $table->ulid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'op_id']);
            $table->unique(['organization_id', 'source_module', 'source_type', 'source_id'], 'pro_requisitions_source_unique');
            $table->index(['organization_id', 'status']);
        });

        Schema::create('pro_requisition_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->foreignUlid('requisition_id')->constrained('pro_requisitions')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->ulid('item_id');
            $table->unsignedBigInteger('quantity_milli');
            $table->unsignedBigInteger('est_unit_cost_minor')->nullable();
            // Put on approved purchase orders so far.
            $table->unsignedBigInteger('ordered_milli')->default(0);
            $table->string('note', 255)->nullable();
        });

        Schema::create('pro_rfqs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 40);
            // open, awarded, cancelled
            $table->string('status', 20);
            $table->ulid('requisition_id')->nullable();
            $table->date('due_date')->nullable();
            $table->string('note', 500)->nullable();
            $table->ulid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
        });

        Schema::create('pro_rfq_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->foreignUlid('rfq_id')->constrained('pro_rfqs')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->ulid('item_id');
            $table->ulid('requisition_line_id')->nullable();
            $table->unsignedBigInteger('quantity_milli');
        });

        Schema::create('pro_quotes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->foreignUlid('rfq_id')->constrained('pro_rfqs')->restrictOnDelete();
            $table->ulid('party_id');
            $table->string('reference', 80)->nullable();
            $table->date('valid_until')->nullable();
            $table->unsignedSmallInteger('lead_days')->nullable();
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->boolean('chosen')->default(false);
            $table->ulid('created_by')->nullable();
            $table->timestamps();

            $table->unique(['rfq_id', 'party_id']);
        });

        Schema::create('pro_quote_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->foreignUlid('quote_id')->constrained('pro_quotes')->restrictOnDelete();
            $table->foreignUlid('rfq_line_id')->constrained('pro_rfq_lines')->restrictOnDelete();
            $table->unsignedBigInteger('unit_price_minor');
        });

        Schema::create('pro_orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 40)->nullable();
            // draft, submitted, approved, sent, partly_received, received, closed, cancelled
            $table->string('status', 20);
            $table->ulid('party_id');
            $table->ulid('warehouse_id');
            $table->char('currency_code', 3);
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->string('terms', 1000)->nullable();
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->ulid('quote_id')->nullable();
            $table->ulid('created_by')->nullable();
            $table->ulid('submitted_by')->nullable();
            $table->ulid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->unique(['organization_id', 'op_id']);
            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'party_id']);
        });

        Schema::create('pro_order_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->foreignUlid('order_id')->constrained('pro_orders')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->ulid('item_id');
            $table->ulid('requisition_line_id')->nullable();
            $table->unsignedBigInteger('quantity_milli');
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedBigInteger('received_milli')->default(0);
            $table->unsignedBigInteger('rejected_milli')->default(0);
            $table->string('note', 255)->nullable();
        });

        Schema::create('pro_receipts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->foreignUlid('order_id')->constrained('pro_orders')->restrictOnDelete();
            // The Inventory receipt that put the goods in stock (null when all were rejected).
            $table->ulid('inventory_document_id')->nullable();
            $table->string('grn_number', 40)->nullable();
            $table->date('received_on');
            $table->string('delivery_note', 80)->nullable();
            $table->unsignedBigInteger('value_minor')->default(0);
            // Accounting's draft bill made from it.
            $table->ulid('bill_id')->nullable();
            $table->timestamp('billed_at')->nullable();
            $table->ulid('received_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'op_id']);
            $table->unique('bill_id');
        });

        Schema::create('pro_receipt_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->foreignUlid('receipt_id')->constrained('pro_receipts')->restrictOnDelete();
            $table->foreignUlid('order_line_id')->constrained('pro_order_lines')->restrictOnDelete();
            $table->unsignedBigInteger('quantity_milli');
            $table->unsignedBigInteger('rejected_milli')->default(0);
            $table->string('batch_number', 60)->nullable();
            $table->date('expires_on')->nullable();
        });

        Schema::create('pro_supplier_profiles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('party_id');
            // On the approved supplier list (rule procurement.approved_suppliers_only).
            $table->boolean('approved')->default(false);
            $table->ulid('approved_by')->nullable();
            $table->json('categories')->nullable();
            $table->string('notes', 1000)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'party_id']);
        });

        Schema::create('pro_sequences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('kind', 20);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('next')->default(1);

            $table->unique(['organization_id', 'kind', 'year']);
        });
    }

    public function down(): void
    {
        foreach (['pro_sequences', 'pro_supplier_profiles', 'pro_receipt_lines', 'pro_receipts', 'pro_order_lines', 'pro_orders',
            'pro_quote_lines', 'pro_quotes', 'pro_rfq_lines', 'pro_rfqs', 'pro_requisition_lines', 'pro_requisitions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
