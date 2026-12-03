<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DL-3a-1: money collected from dealers (cash, cheque, mobile wallet, bank
 * deposit), the cheque life-cycle (received, deposited, cleared or bounced),
 * how a cleared collection was applied to the dealer's invoices in
 * Accounting (one receipt per invoice), and every status change. The amount
 * never changes; a mistake is cancelled before the money moved, a bounce
 * voids the receipts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ds_collections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('dealer_id');
            $table->string('number', 40);
            // cash, cheque, mfs, bank_deposit
            $table->string('method', 20);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('collected_on');
            // A deposit slip number or a wallet transaction id.
            $table->string('reference', 100)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('cheque_no', 40)->nullable();
            $table->date('cheque_date')->nullable();
            $table->string('mfs_provider', 30)->nullable();
            // received, deposited, cleared, bounced, cancelled
            $table->string('status', 20);
            $table->date('deposited_on')->nullable();
            $table->date('cleared_on')->nullable();
            $table->date('bounced_on')->nullable();
            // What reached the dealer's invoices; the rest waits on account.
            $table->unsignedBigInteger('applied_minor')->default(0);
            $table->ulid('bounce_fee_invoice_id')->nullable();
            $table->string('note', 300)->nullable();
            $table->string('slip_path', 255)->nullable();
            $table->string('slip_mime', 100)->nullable();
            $table->ulid('collected_by');
            $table->ulid('cleared_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'op_id']);
            $table->unique(['organization_id', 'number']);
            $table->index(['organization_id', 'dealer_id', 'status']);
            $table->index(['organization_id', 'status', 'collected_on']);
        });

        Schema::create('ds_collection_allocations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('collection_id');
            $table->ulid('invoice_id');
            $table->unsignedBigInteger('amount_minor');
            $table->ulid('receipt_id');
            $table->string('receipt_status', 20);
            $table->timestamp('voided_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['organization_id', 'collection_id']);
        });

        Schema::create('ds_collection_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('collection_id');
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->string('note', 300)->nullable();
            $table->ulid('by')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['organization_id', 'collection_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ds_collection_events');
        Schema::dropIfExists('ds_collection_allocations');
        Schema::dropIfExists('ds_collections');
    }
};
