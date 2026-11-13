<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-3a: online admission.
 *
 * - edu_admission_rounds: a call for applications to one class of one
 *   session at a campus (open and close dates, seats, the application fee
 *   in minor units, the papers asked for, the test date, words for the
 *   applicant). draft -> open -> closed; changed with the version read.
 * - edu_admission_files: a photo or paper an applicant sent, on the private
 *   disk; opened by the office only through a short-lived signed link.
 * - edu_admissions gains the round, the test score (hundredths), the
 *   applicant's phone as a keyed hash (limits and duplicates without
 *   reading the applicant), the SMS code check, when it was confirmed (an
 *   online application reaches the office only then), the fee asked and
 *   paid (minor units) and the applicant's language.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('edu_admission_rounds', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            // The campus (company or branch) that takes the applications.
            $table->ulid('unit_id');
            $table->ulid('session_id');
            $table->ulid('program_id');
            $table->ulid('level_id');
            $table->json('name');
            $table->date('opens_on');
            $table->date('closes_on');
            // Empty: no limit.
            $table->unsignedInteger('seats')->nullable();
            $table->unsignedBigInteger('fee_minor')->default(0);
            $table->char('currency_code', 3);
            // [{key, name: {locale: text}, required}]
            $table->json('documents')->nullable();
            $table->boolean('photo_required')->default(false);
            $table->date('test_on')->nullable();
            $table->json('instructions')->nullable();
            // draft | open | closed
            $table->string('status', 10)->default('draft');
            $table->ulid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'status'], 'edu_admission_rounds_status_index');
        });

        Schema::create('edu_admission_files', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('admission_id');
            // "photo" or the round's paper key.
            $table->string('kind', 40);
            $table->string('path', 255);
            $table->string('mime', 60);
            $table->unsignedInteger('size');
            $table->timestamps();

            $table->index(['organization_id', 'admission_id'], 'edu_admission_files_admission_index');
        });

        Schema::table('edu_admissions', function (Blueprint $table) {
            $table->ulid('round_id')->nullable()->after('session_id');
            $table->unsignedInteger('test_score_centi')->nullable()->after('status');
            $table->string('phone_hash', 64)->nullable()->after('test_score_centi');
            $table->string('code_hash', 64)->nullable()->after('phone_hash');
            $table->unsignedTinyInteger('code_tries')->default(0)->after('code_hash');
            $table->timestamp('confirmed_at')->nullable()->after('code_tries');
            $table->unsignedBigInteger('fee_minor')->default(0)->after('confirmed_at');
            $table->unsignedBigInteger('fee_paid_minor')->default(0)->after('fee_minor');
            $table->string('fee_ref', 80)->nullable()->after('fee_paid_minor');
            $table->string('locale', 10)->nullable()->after('fee_ref');

            $table->index(['organization_id', 'round_id', 'status'], 'edu_admissions_round_index');
            $table->index(['organization_id', 'phone_hash'], 'edu_admissions_phone_index');
        });

        // Applications made so far came from the office or CRM: they count as confirmed.
        DB::table('edu_admissions')->whereNull('confirmed_at')->orderBy('id')->select(['id', 'created_at'])->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                DB::table('edu_admissions')->where('id', $row->id)->update(['confirmed_at' => $row->created_at ?? now()]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('edu_admissions', function (Blueprint $table) {
            $table->dropIndex('edu_admissions_round_index');
            $table->dropIndex('edu_admissions_phone_index');
            $table->dropColumn(['round_id', 'test_score_centi', 'phone_hash', 'code_hash', 'code_tries', 'confirmed_at', 'fee_minor', 'fee_paid_minor', 'fee_ref', 'locale']);
        });
        Schema::dropIfExists('edu_admission_files');
        Schema::dropIfExists('edu_admission_rounds');
    }
};
