<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-14: scholarships funded by donors (module education_fees).
 *
 * - fee_donors: a person or an organization that gives money for
 *   scholarships; a record only (no login). show_name: the donor agreed to
 *   be named to families.
 * - fee_scholarships: a scheme. pays_as "discount": the institution bears it
 *   (an approved award becomes a fee concession); "fund": the donor's money
 *   pays the student's bills (and stipends). Percent (basis points) or a
 *   fixed amount per bill, one head or all, optional seats.
 * - fee_scholarship_awards: a student chosen for a scheme; another person
 *   approves it when the rule asks for that.
 * - fee_fund_moves: the donor's fund, append-only: gifts in (+), bills paid
 *   and stipends out (−), reversals of voided receipts (+). The balance is
 *   the sum.
 * - fee_stipends: cash paid to a student from a fund, asked by one person
 *   and paid when another approves it.
 *
 * Money is integer minor units in the institution's currency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_donors', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            // person | organization
            $table->string('kind', 12);
            $table->string('name', 160);
            $table->string('phone', 30)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('address', 300)->nullable();
            $table->string('note', 300)->nullable();
            $table->boolean('show_name')->default(false);
            // active | archived
            $table->string('status', 10)->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'unit_id', 'status'], 'fee_donors_unit_index');
        });

        Schema::create('fee_scholarships', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            // Empty: the institution's own (a discount).
            $table->ulid('donor_id')->nullable();
            $table->string('name', 160);
            // discount | fund
            $table->string('pays_as', 10);
            // percent | fixed
            $table->string('mode', 8);
            $table->unsignedSmallInteger('percent_bp')->nullable();
            $table->bigInteger('amount_minor')->nullable();
            // Empty: every head that allows discounts.
            $table->ulid('head_id')->nullable();
            $table->unsignedInteger('seats')->nullable();
            $table->string('criteria', 500)->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            // open | closed
            $table->string('status', 10)->default('open');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'unit_id', 'status'], 'fee_scholarships_unit_index');
            $table->index(['organization_id', 'donor_id'], 'fee_scholarships_donor_index');
        });

        Schema::create('fee_scholarship_awards', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('scholarship_id');
            $table->ulid('student_id');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            // pending | active | rejected | ended
            $table->string('status', 10);
            // A discount scheme's award: the concession it became.
            $table->ulid('concession_id')->nullable();
            $table->string('note', 300)->nullable();
            $table->ulid('requested_by')->nullable();
            $table->ulid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'scholarship_id', 'status'], 'fee_awards_scholarship_index');
            $table->index(['organization_id', 'student_id', 'status'], 'fee_awards_student_index');
        });

        Schema::create('fee_fund_moves', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('donor_id');
            $table->ulid('scholarship_id')->nullable();
            $table->ulid('award_id')->nullable();
            $table->ulid('student_id')->nullable();
            // gift | bill_paid | stipend | reversal (a voided receipt) | returned (a cancelled bill)
            $table->string('kind', 10);
            // Signed: + into the fund, − out of it.
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            // gift and stipend: cash | bank | mobile
            $table->string('method', 10)->nullable();
            $table->string('reference', 80)->nullable();
            $table->date('moved_on');
            $table->ulid('bill_id')->nullable();
            $table->ulid('receipt_id')->nullable();
            $table->ulid('stipend_id')->nullable();
            $table->string('note', 300)->nullable();
            $table->ulid('created_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'donor_id'], 'fee_fund_moves_donor_index');
            $table->index(['organization_id', 'award_id', 'bill_id'], 'fee_fund_moves_award_index');
            $table->index(['organization_id', 'receipt_id'], 'fee_fund_moves_receipt_index');
            $table->unique(['organization_id', 'op_id'], 'fee_fund_moves_op_unique');
        });

        Schema::create('fee_stipends', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('award_id');
            $table->ulid('scholarship_id');
            $table->ulid('donor_id');
            $table->ulid('student_id');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('method', 10);
            $table->string('reference', 80)->nullable();
            $table->date('paid_on');
            $table->string('note', 300)->nullable();
            // pending | paid | rejected
            $table->string('status', 10);
            $table->ulid('requested_by')->nullable();
            $table->ulid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'status'], 'fee_stipends_status_index');
            $table->unique(['organization_id', 'op_id'], 'fee_stipends_op_unique');
        });
    }

    public function down(): void
    {
        foreach (['fee_stipends', 'fee_fund_moves', 'fee_scholarship_awards', 'fee_scholarships', 'fee_donors'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
