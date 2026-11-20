<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * MF-9 part 1 (export: back-to-back L/Cs, amendments, permits), in the client's database:
 * - fac_btb_lcs: an L/C the factory opens for a supplier against a buyer's
 *   (master) L/C: bank, supplier (Accounting vendor), amount (minor units, the
 *   master's currency), purpose, usance days, expiry; accepted (the bank took
 *   the supplier's documents: value and maturity date), paid, closed, cancelled.
 * - fac_btb_lc_pos: the purchase orders it pays for (Procurement's, or a typed
 *   reference when Procurement is off).
 * - fac_lc_amendments: a change to a master or BTB L/C's terms (old → new),
 *   asked by one person and approved by another (maker-checker), or applied at
 *   once where the company does not ask for approval.
 * - fac_lc_permits: papers a country wants for an L/C (Bangladesh: UD, UP),
 *   with a scan kept outside public storage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fac_btb_lcs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('lc_id');
            $table->string('number', 60);
            $table->date('opened_on');
            $table->string('bank', 150);
            $table->ulid('supplier_id');
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            // fabric | yarn | trims | accessories | packing | other
            $table->string('purpose', 20);
            // Days after acceptance the bank pays (0 = at sight).
            $table->unsignedSmallInteger('usance_days')->default(0);
            $table->date('expires_on');
            // open → accepted → paid → closed; open → cancelled
            $table->string('status', 12)->default('open');
            $table->date('accepted_on')->nullable();
            $table->unsignedBigInteger('accepted_minor')->nullable();
            $table->date('maturity_on')->nullable();
            $table->date('paid_on')->nullable();
            $table->unsignedBigInteger('paid_minor')->nullable();
            $table->string('note', 500)->nullable();
            $table->ulid('created_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'fac_btb_lcs_number_unique');
            $table->index(['organization_id', 'lc_id'], 'fac_btb_lcs_lc_index');
            $table->index(['organization_id', 'status', 'maturity_on'], 'fac_btb_lcs_maturity_index');
        });

        Schema::create('fac_btb_lc_pos', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('btb_lc_id');
            // Procurement's purchase order, or null with a typed reference.
            $table->ulid('po_id')->nullable();
            $table->string('reference', 60);
            $table->timestamps();

            $table->unique(['organization_id', 'po_id'], 'fac_btb_lc_pos_po_unique');
            $table->index(['organization_id', 'btb_lc_id'], 'fac_btb_lc_pos_btb_index');
        });

        Schema::create('fac_lc_amendments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            // master | btb
            $table->string('lc_kind', 6);
            $table->ulid('lc_id');
            $table->unsignedSmallInteger('number');
            // {field: {old, new}}
            $table->json('changes');
            $table->string('reason', 500);
            // pending → approved | rejected | cancelled
            $table->string('status', 10)->default('pending');
            $table->ulid('requested_by');
            $table->ulid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'lc_kind', 'lc_id', 'number'], 'fac_lc_amendments_number_unique');
            $table->index(['organization_id', 'status'], 'fac_lc_amendments_status_index');
        });

        Schema::create('fac_lc_permits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('lc_id');
            // A key from rule factory_erp.export_permit_types (ud, up, …).
            $table->string('type', 30);
            $table->string('number', 60);
            $table->date('issued_on');
            $table->unsignedBigInteger('value_minor')->nullable();
            $table->string('file_path', 255)->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedInteger('size_bytes')->nullable();
            $table->string('note', 500)->nullable();
            $table->ulid('created_by');
            $table->timestamps();

            $table->unique(['organization_id', 'lc_id', 'type', 'number'], 'fac_lc_permits_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fac_lc_permits');
        Schema::dropIfExists('fac_lc_amendments');
        Schema::dropIfExists('fac_btb_lc_pos');
        Schema::dropIfExists('fac_btb_lcs');
    }
};
