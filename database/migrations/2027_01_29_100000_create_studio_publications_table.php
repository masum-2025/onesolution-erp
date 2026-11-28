<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VB-5a: a Studio blueprint published for the no-code runtime.
 *
 * One row per version of an app (its key): a frozen copy of the blueprint
 * (text, so the order stays), sent by one house owner and approved or
 * rejected by another (maker-checker). An approved version never changes;
 * a newer one is a new row. Retired: no new installs (installed companies
 * keep it). The draft may be removed later; the publication stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_publications', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('partner_id');
            $table->ulid('blueprint_id')->nullable();
            $table->string('key', 40);
            $table->unsignedInteger('version');
            $table->json('name');
            $table->longText('blueprint');
            $table->char('sha256', 64);
            // pending, approved, rejected, retired
            $table->string('status', 20)->default('pending');
            $table->string('note', 500)->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->ulid('submitted_by');
            $table->ulid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->ulid('retired_by')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();

            $table->unique(['partner_id', 'key', 'version'], 'studio_publications_version_unique');
            $table->index(['partner_id', 'status'], 'studio_publications_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_publications');
    }
};
