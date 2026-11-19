<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-6 part 2: job work (subcontract) for any factory.
 *
 * - fac_job_orders: pieces of an order's stage (print, embroidery, wash …)
 *   given to an outside vendor (an Accounting party) at a rate per piece or
 *   per dozen in the company's currency, due by a day. Open, closed (every
 *   piece back) or cancelled; billed once (the draft bill in Accounting).
 * - fac_job_moves: pieces sent out (one gate pass per sending) and back
 *   (good and rejects, written as the stage's pieces), per variant.
 *   Append-only: a wrong row is voided with a reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fac_job_orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 30);
            $table->ulid('order_id');
            $table->ulid('stage_id');
            $table->ulid('vendor_party_id');
            $table->unsignedBigInteger('rate_minor');
            $table->char('currency', 3);
            // piece | dozen
            $table->string('rate_per', 10);
            $table->date('due_on');
            // open | closed | cancelled
            $table->string('status', 12)->default('open');
            $table->string('note', 300)->nullable();
            $table->string('cancelled_reason', 300)->nullable();
            $table->ulid('bill_id')->nullable();
            $table->unsignedBigInteger('billed_minor')->nullable();
            $table->timestamp('billed_at')->nullable();
            $table->ulid('created_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'fac_job_orders_number_unique');
            $table->index(['organization_id', 'order_id'], 'fac_job_orders_order_index');
            $table->index(['organization_id', 'status', 'due_on'], 'fac_job_orders_status_index');
        });

        Schema::create('fac_job_moves', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('job_order_id');
            $table->ulid('order_id');
            // send | receive
            $table->string('kind', 10);
            $table->string('variant_key', 191);
            // Sent: pieces; back: good pieces.
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('rejects')->default(0);
            $table->date('moved_on');
            $table->string('gate_pass_no', 40)->nullable();
            $table->ulid('stage_move_id')->nullable();
            $table->ulid('created_by');
            $table->timestamp('voided_at')->nullable();
            $table->ulid('voided_by')->nullable();
            $table->string('void_reason', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'op_id'], 'fac_job_moves_op_unique');
            $table->index(['organization_id', 'job_order_id'], 'fac_job_moves_job_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fac_job_moves');
        Schema::dropIfExists('fac_job_orders');
    }
};
