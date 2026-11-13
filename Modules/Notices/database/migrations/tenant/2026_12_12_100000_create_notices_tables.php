<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-2: notices and messages.
 *
 * - notice_notices: one notice (title and body per language) of a unit, its
 *   audience (staff, roles, people, and with Education classes, sections,
 *   students, guardians), its channels (board, sms, mail), "show on website",
 *   "ask to acknowledge", and when it goes (now or at send_at). Counts are
 *   filled when it is sent. op_id makes a resent "create" harmless.
 * - notice_recipients: who it went to: a login (sees it on the board, read
 *   and acknowledged times) or only a phone or mail kept on a record. The
 *   address is kept masked; values hold the fields filled in for that person.
 * - notice_templates: wording kept for reuse, with fields ({student_name}…).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notice_notices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->json('title');
            $table->json('body');
            $table->json('channels');
            $table->json('audience');
            $table->boolean('show_on_website')->default(false);
            $table->boolean('requires_ack')->default(false);
            // draft, scheduled, sending, sent, cancelled
            $table->string('status', 20)->default('draft');
            $table->timestamp('send_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('sms_count')->default(0);
            $table->unsignedInteger('sms_parts')->default(0);
            $table->unsignedInteger('mail_count')->default(0);
            // Why some SMS did not go (sms_off, daily_limit), null when all went.
            $table->string('sms_skipped', 30)->nullable();
            $table->ulid('created_by');
            $table->ulid('sent_by')->nullable();
            $table->ulid('op_id')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'unit_id', 'status'], 'notice_notices_unit_index');
            $table->index(['status', 'send_at'], 'notice_notices_due_index');
            $table->unique(['organization_id', 'op_id'], 'notice_notices_op_unique');
        });

        Schema::create('notice_recipients', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('notice_id');
            $table->ulid('user_id')->nullable();
            // The record the message is about (education.student), when there is one.
            $table->string('subject_type', 40)->nullable();
            $table->ulid('subject_id')->nullable();
            $table->string('name', 150);
            // staff, student, guardian, person
            $table->string('kind', 20);
            $table->string('sms_to', 40)->nullable();
            $table->string('mail_to', 150)->nullable();
            $table->json('values')->nullable();
            // Shown on their board (a login, and the notice went on the board).
            $table->boolean('on_board')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'notice_id'], 'notice_recipients_notice_index');
            $table->index(['organization_id', 'user_id', 'on_board'], 'notice_recipients_user_index');
        });

        Schema::create('notice_templates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->json('name');
            $table->json('title');
            $table->json('body');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'is_active'], 'notice_templates_org_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notice_templates');
        Schema::dropIfExists('notice_recipients');
        Schema::dropIfExists('notice_notices');
    }
};
