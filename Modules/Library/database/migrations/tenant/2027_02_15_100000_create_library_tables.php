<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-8: library.
 *
 * - library_books: a title in the catalogue (name per language), its price
 *   (minor units and currency) and an optional cover kept privately.
 * - library_copies: each physical copy, with its own accession number (a
 *   running number per company) and an optional printed barcode; where it
 *   is (unit) and its state (available, on_loan, lost, damaged, withdrawn).
 * - library_members: who may borrow: a student (Education), a staff member
 *   (HRM) or someone else kept here; the person's id from the other module,
 *   never a foreign key into it. card_no is printed on the library card.
 * - library_loans: one copy lent to one member: issued, due, returned (or
 *   lost), renewals, the late reminders sent. op_id makes a resent issue
 *   from a phone harmless.
 * - library_fines: money owed for a loan (late, lost, damaged). The amount
 *   never changes after it is made; it is settled once: billed on a fee
 *   bill, paid at the desk, or waived with a reason.
 * - library_ebooks: a file (PDF or EPUB) kept privately, for everyone or
 *   one class (level) and subject; opened through a short-lived signed link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_books', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->json('title');
            // Titles in every language, authors and ISBN in lower case: one LIKE that works on any database.
            $table->string('search_text', 700)->nullable();
            $table->string('authors', 255)->nullable();
            $table->string('isbn', 20)->nullable();
            $table->string('publisher', 150)->nullable();
            $table->string('edition', 50)->nullable();
            // A language code (bn, en, ar…) the book is written in.
            $table->string('language', 10)->nullable();
            $table->string('subject', 100)->nullable();
            // Shelf, almirah or call number.
            $table->string('shelf', 50)->nullable();
            $table->bigInteger('price_minor')->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('cover_path')->nullable();
            $table->string('cover_mime', 50)->nullable();
            $table->boolean('is_active')->default(true);
            $table->ulid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'is_active'], 'library_books_org_index');
            $table->index(['organization_id', 'isbn'], 'library_books_isbn_index');
        });

        Schema::create('library_copies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('book_id');
            $table->ulid('unit_id');
            $table->unsignedInteger('accession_seq');
            $table->string('accession_no', 30);
            $table->string('barcode', 50)->nullable();
            $table->string('status', 12)->default('available');
            $table->date('acquired_on')->nullable();
            $table->string('note', 255)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'accession_no'], 'library_copies_accession_unique');
            $table->unique(['organization_id', 'barcode'], 'library_copies_barcode_unique');
            $table->index(['organization_id', 'book_id', 'status'], 'library_copies_book_index');
            $table->index(['organization_id', 'unit_id', 'status'], 'library_copies_unit_index');
        });

        Schema::create('library_members', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            // student, staff, other
            $table->string('type', 10);
            // The student's or employee's id in Education or HRM; null for "other".
            $table->ulid('person_id')->nullable();
            $table->unsignedInteger('card_seq');
            $table->string('card_no', 30);
            // Only for "other": students and staff are read from their own module.
            $table->string('name', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->boolean('is_active')->default(true);
            $table->date('expires_on')->nullable();
            $table->ulid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'card_no'], 'library_members_card_unique');
            $table->unique(['organization_id', 'type', 'person_id'], 'library_members_person_unique');
            $table->index(['organization_id', 'type', 'is_active'], 'library_members_type_index');
        });

        Schema::create('library_loans', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('copy_id');
            $table->ulid('book_id');
            $table->ulid('member_id');
            // open, returned, lost
            $table->string('status', 10)->default('open');
            $table->date('issued_on');
            $table->date('due_on');
            $table->date('returned_on')->nullable();
            $table->unsignedSmallInteger('renewals')->default(0);
            // good, damaged (when it came back)
            $table->string('return_condition', 10)->nullable();
            $table->date('reminded_on')->nullable();
            $table->ulid('issued_by')->nullable();
            $table->ulid('returned_by')->nullable();
            $table->ulid('op_id')->nullable();
            $table->ulid('return_op_id')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'member_id', 'status'], 'library_loans_member_index');
            $table->index(['organization_id', 'copy_id', 'status'], 'library_loans_copy_index');
            $table->index(['organization_id', 'status', 'due_on'], 'library_loans_due_index');
            $table->index(['organization_id', 'book_id'], 'library_loans_book_index');
            $table->unique(['organization_id', 'op_id'], 'library_loans_op_unique');
            $table->unique(['organization_id', 'return_op_id'], 'library_loans_return_op_unique');
        });

        Schema::create('library_fines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('loan_id');
            $table->ulid('member_id');
            // late, lost, damaged
            $table->string('kind', 10);
            $table->unsignedInteger('days_late')->default(0);
            $table->bigInteger('amount_minor');
            $table->string('currency', 3);
            // due, billed, paid, waived
            $table->string('status', 10)->default('due');
            // Where it went: the fee bill, or the desk.
            $table->ulid('bill_id')->nullable();
            $table->string('bill_number', 40)->nullable();
            $table->string('method', 10)->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->ulid('settled_by')->nullable();
            $table->ulid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'member_id', 'status'], 'library_fines_member_index');
            $table->index(['organization_id', 'status'], 'library_fines_status_index');
            $table->unique(['organization_id', 'loan_id', 'kind'], 'library_fines_loan_kind_unique');
        });

        Schema::create('library_ebooks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->json('title');
            $table->string('search_text', 700)->nullable();
            $table->string('authors', 255)->nullable();
            $table->string('edition', 50)->nullable();
            $table->string('language', 10)->nullable();
            // With Education: one class (level) and subject; null for everyone.
            $table->ulid('level_id')->nullable();
            $table->ulid('subject_id')->nullable();
            $table->string('file_path');
            $table->string('file_mime', 80);
            $table->unsignedBigInteger('file_bytes');
            $table->string('cover_path')->nullable();
            $table->string('cover_mime', 50)->nullable();
            $table->boolean('is_active')->default(true);
            $table->ulid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'is_active', 'level_id'], 'library_ebooks_level_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_ebooks');
        Schema::dropIfExists('library_fines');
        Schema::dropIfExists('library_loans');
        Schema::dropIfExists('library_members');
        Schema::dropIfExists('library_copies');
        Schema::dropIfExists('library_books');
    }
};
