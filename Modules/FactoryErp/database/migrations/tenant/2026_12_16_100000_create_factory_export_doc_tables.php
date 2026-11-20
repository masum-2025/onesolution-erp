<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * MF-9 part 2 (export document sets and bank submission), in the client's database:
 * - fac_export_docs: a set of export documents for shipments under one L/C,
 *   presented to the bank: number, value (server sum, minor units, the L/C
 *   currency), draft → submitted → (discrepant →) accepted → realised (part 3) |
 *   cancelled; submitted / accepted dates, the bank reference (FDBC no.), the
 *   due date (accepted + the L/C payment days), discrepancy codes found by the
 *   system and the bank notes.
 * - fac_export_doc_shipments: the shipped shipments in a set (one live set each).
 * - fac_export_doc_items: the checklist, from the L/C documents: reference,
 *   date, done, a scan outside public storage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fac_export_docs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('lc_id');
            $table->string('number', 40);
            $table->char('currency', 3);
            $table->unsignedBigInteger('value_minor')->default(0);
            // draft | submitted | discrepant | accepted | realised | cancelled
            $table->string('status', 12)->default('draft');
            $table->date('submitted_on')->nullable();
            $table->string('bank_ref', 60)->nullable();
            $table->date('accepted_on')->nullable();
            $table->date('due_on')->nullable();
            $table->boolean('buyer_waived')->default(false);
            // Codes the system found (lc_late, lc_over, presented_late …).
            $table->json('discrepancies')->nullable();
            // What the bank wrote back.
            $table->json('bank_notes')->nullable();
            $table->string('note', 500)->nullable();
            $table->ulid('created_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'fac_export_docs_number_unique');
            $table->index(['organization_id', 'lc_id'], 'fac_export_docs_lc_index');
            $table->index(['organization_id', 'status', 'due_on'], 'fac_export_docs_due_index');
        });

        Schema::create('fac_export_doc_shipments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('export_doc_id');
            $table->ulid('shipment_id');
            $table->timestamps();

            $table->unique(['organization_id', 'shipment_id'], 'fac_export_doc_shipments_unique');
            $table->index(['organization_id', 'export_doc_id'], 'fac_export_doc_shipments_doc_index');
        });

        Schema::create('fac_export_doc_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('export_doc_id');
            // A key of LetterOfCredit::DOCUMENTS.
            $table->string('document', 40);
            $table->boolean('required')->default(true);
            $table->string('ref_no', 60)->nullable();
            $table->date('issued_on')->nullable();
            $table->boolean('done')->default(false);
            $table->string('file_path', 255)->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedInteger('size_bytes')->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'export_doc_id', 'document'], 'fac_export_doc_items_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fac_export_doc_items');
        Schema::dropIfExists('fac_export_doc_shipments');
        Schema::dropIfExists('fac_export_docs');
    }
};
