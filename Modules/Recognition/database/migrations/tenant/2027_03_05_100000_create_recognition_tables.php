<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-16: recognition (awards), for every sector.
 *
 * - recognition_award_types: a kind of award of the company ("Best
 *   student", "Teacher of the month"), name and text per language.
 * - recognition_awards: one award to one person (an employee from HRM, a
 *   student from Education, or someone named here): title per language,
 *   reason, day, a gift and/or cash (integer minor units with the currency).
 *   Awards given together to a team share a batch_id. A cash award above
 *   the rule recognition.approval_amount waits for a second person
 *   (maker-checker); the rest are approved when given. show_on_web puts it
 *   on the website's wall of fame, with the consent recorded (who agreed,
 *   how, when) where the rule recognition.web_needs_consent asks for it.
 *
 * Person ids from other modules are kept as ids, never as foreign keys into
 * their tables; the name is kept too, so the award still reads right when
 * that module is later switched off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recognition_award_types', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('code', 20);
            $table->json('name');
            $table->json('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'recognition_types_code_unique');
        });

        Schema::create('recognition_awards', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->ulid('award_type_id')->nullable();
            $table->ulid('batch_id')->nullable();
            $table->string('recipient_type', 20);
            $table->ulid('recipient_id')->nullable();
            $table->string('recipient_name', 150);
            $table->json('title');
            $table->text('reason')->nullable();
            $table->date('awarded_on');
            $table->string('gift', 150)->nullable();
            $table->unsignedBigInteger('cash_minor')->default(0);
            $table->string('currency', 3)->nullable();
            $table->string('status', 20)->default('approved');
            $table->ulid('given_by');
            $table->ulid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->boolean('show_on_web')->default(false);
            $table->string('consent_source', 20)->nullable();
            $table->string('consent_note', 300)->nullable();
            $table->ulid('consent_by')->nullable();
            $table->timestamp('consent_at')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'status', 'awarded_on'], 'recognition_awards_status_index');
            $table->index(['organization_id', 'recipient_type', 'recipient_id'], 'recognition_awards_recipient_index');
            $table->index(['organization_id', 'batch_id'], 'recognition_awards_batch_index');
            // One op_id per giving (a team's rows share it): sent again, the same rows come back.
            $table->index(['organization_id', 'op_id'], 'recognition_awards_op_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recognition_awards');
        Schema::dropIfExists('recognition_award_types');
    }
};
