<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A company's own mail server (MAIL-CO): its notices go out through its own
 * SMTP, from its own address. One row per company; the password is
 * encrypted at rest and never shown again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_mail_servers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('host', 190);
            $table->unsignedSmallInteger('port');
            // ssl = TLS from the start (465); starttls = TLS after hello (587, 25, 2525). Never plain.
            $table->string('encryption', 10);
            $table->string('username', 190);
            $table->text('password');
            $table->string('from_address', 190);
            $table->string('from_name', 120)->nullable();
            $table->string('reply_to', 190)->nullable();
            // untested → active after a test mail; failing when a send fails (mail then goes the platform's way).
            $table->string('status', 10)->default('untested');
            $table->timestamp('tested_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->ulid('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_mail_servers');
    }
};
