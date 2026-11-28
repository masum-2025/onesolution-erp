<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VB-5a: no-code apps a company installed.
 *
 * One row per app (its key) per company, naming the approved version the
 * company runs; a newer version is taken only by an upgrade. Switched off,
 * the app stops for the company and its records stay (never deleted).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nocode_installs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('app_key', 40);
            $table->ulid('publication_id');
            $table->unsignedInteger('app_version');
            $table->boolean('is_active')->default(true);
            $table->ulid('installed_by');
            $table->ulid('updated_by');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'app_key'], 'nocode_installs_app_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nocode_installs');
    }
};
