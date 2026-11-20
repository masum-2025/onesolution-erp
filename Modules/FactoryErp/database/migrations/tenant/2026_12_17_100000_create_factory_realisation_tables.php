<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * MF-9 part 3 (realisation and cash incentive), in the client's database:
 * - fac_realisations: money the buyer's bank paid for an accepted export
 *   document set, append-only (a mistake is a reversal row pointing at the
 *   original, with the amounts negated). In the L/C currency: what was paid,
 *   the buyer's short payment (and why), bank charges, BTB L/Cs the bank paid
 *   from the proceeds, retention (ERQ, from rule factory_erp.erq_percent) and
 *   the net credited; the rate, and the same amounts in the company's own
 *   currency as posted to the books (receipt ids, journal id, exchange
 *   difference). op_id makes the same entry from two clicks one row.
 * - fac_realisation_btbs: the BTB L/Cs a realisation paid (marked paid by it).
 * - fac_incentive_claims: a cash incentive claim on realised sets: base (own
 *   currency), percent from rule factory_erp.cash_incentive_percent, claimed,
 *   filed → received | rejected.
 * - fac_incentive_claim_docs: the sets in a claim (one live claim each).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fac_realisations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('export_doc_id');
            $table->ulid('lc_id');
            // The original row this one cancels (amounts negated), else null.
            $table->ulid('reverses_id')->nullable();
            $table->date('received_on');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->bigInteger('short_minor')->default(0);
            $table->string('short_reason', 300)->nullable();
            $table->bigInteger('bank_charges_minor')->default(0);
            $table->bigInteger('btb_minor')->default(0);
            $table->bigInteger('erq_minor')->default(0);
            $table->bigInteger('net_minor');
            $table->unsignedBigInteger('rate_micro');
            $table->char('own_currency', 3);
            // amount, short, charges and retention at the rate, and the exchange difference against the invoices (gain above zero).
            $table->bigInteger('own_amount_minor');
            $table->bigInteger('own_short_minor')->default(0);
            $table->bigInteger('own_charges_minor')->default(0);
            $table->bigInteger('own_erq_minor')->default(0);
            $table->bigInteger('own_fx_minor')->default(0);
            // Receipts made in Accounting ([{invoice_id, receipt_id, amount_minor, status}]) and the journal for the rest.
            $table->json('receipts')->nullable();
            $table->ulid('journal_id')->nullable();
            $table->string('bank_ref', 60)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('op_id', 64);
            $table->ulid('created_by');
            $table->timestamps();

            $table->unique(['organization_id', 'op_id'], 'fac_realisations_op_unique');
            $table->unique(['organization_id', 'reverses_id'], 'fac_realisations_reverses_unique');
            $table->index(['organization_id', 'export_doc_id'], 'fac_realisations_doc_index');
            $table->index(['organization_id', 'lc_id'], 'fac_realisations_lc_index');
        });

        Schema::create('fac_realisation_btbs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('realisation_id');
            $table->ulid('btb_lc_id');
            $table->unsignedBigInteger('amount_minor');
            $table->timestamps();

            $table->index(['organization_id', 'realisation_id'], 'fac_realisation_btbs_real_index');
            $table->index(['organization_id', 'btb_lc_id'], 'fac_realisation_btbs_btb_index');
        });

        Schema::create('fac_incentive_claims', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('number', 40);
            $table->char('currency', 3);
            $table->unsignedBigInteger('base_minor');
            // Hundredths of a percent (400 = 4 %), from the rule when filed.
            $table->unsignedInteger('percent_bp');
            $table->unsignedBigInteger('claimed_minor');
            // filed | received | rejected
            $table->string('status', 10)->default('filed');
            $table->date('filed_on');
            $table->date('received_on')->nullable();
            $table->unsignedBigInteger('received_minor')->nullable();
            $table->string('bank_ref', 60)->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->string('note', 500)->nullable();
            $table->ulid('created_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'fac_incentive_claims_number_unique');
            $table->index(['organization_id', 'status'], 'fac_incentive_claims_status_index');
        });

        Schema::create('fac_incentive_claim_docs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('claim_id');
            $table->ulid('export_doc_id');
            $table->unsignedBigInteger('base_minor');
            $table->timestamps();

            $table->index(['organization_id', 'claim_id'], 'fac_incentive_claim_docs_claim_index');
            $table->index(['organization_id', 'export_doc_id'], 'fac_incentive_claim_docs_doc_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fac_incentive_claim_docs');
        Schema::dropIfExists('fac_incentive_claims');
        Schema::dropIfExists('fac_realisation_btbs');
        Schema::dropIfExists('fac_realisations');
    }
};
