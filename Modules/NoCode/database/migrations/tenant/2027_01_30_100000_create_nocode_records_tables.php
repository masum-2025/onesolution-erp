<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VB-5b: records of no-code apps, in one portable shape for every app.
 *
 * - nocode_records: one record of an app's entity at a unit; its fields in
 *   data (JSON, read and written whole), its number, status and title
 *   kept as columns. The app version it was last written with. op_id makes
 *   a resent "create" harmless; version guards against lost changes.
 * - nocode_values: one row per field that can be searched, filtered,
 *   sorted or linked (text, number, date, choice, link), so lists never
 *   read JSON. A unique field also fills unique_value, which a unique
 *   index guards on MySQL and PostgreSQL alike.
 * - nocode_sequences: the next number per app, entity and year ("SR-2026-00001").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nocode_records', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('unit_id');
            $table->string('app_key', 40);
            $table->string('entity', 40);
            $table->unsignedInteger('app_version');
            $table->json('data');
            $table->string('number', 40)->nullable();
            $table->string('status', 40)->nullable();
            $table->string('title', 191)->nullable();
            $table->char('currency', 3)->nullable();
            $table->ulid('created_by');
            $table->ulid('updated_by');
            $table->ulid('submitted_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['organization_id', 'app_key', 'entity', 'unit_id'], 'nocode_records_unit_index');
            $table->index(['organization_id', 'app_key', 'entity', 'status'], 'nocode_records_status_index');
            $table->unique(['organization_id', 'op_id'], 'nocode_records_op_unique');
        });

        Schema::create('nocode_values', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('record_id');
            $table->string('app_key', 40);
            $table->string('entity', 40);
            $table->string('field', 40);
            $table->string('text_value', 191)->nullable();
            $table->bigInteger('number_value')->nullable();
            $table->date('date_value')->nullable();
            $table->string('unique_value', 191)->nullable();

            $table->unique(['record_id', 'field'], 'nocode_values_field_unique');
            $table->index(['organization_id', 'app_key', 'entity', 'field', 'text_value'], 'nocode_values_text_index');
            $table->index(['organization_id', 'app_key', 'entity', 'field', 'number_value'], 'nocode_values_number_index');
            $table->index(['organization_id', 'app_key', 'entity', 'field', 'date_value'], 'nocode_values_date_index');
            $table->unique(['organization_id', 'app_key', 'entity', 'field', 'unique_value'], 'nocode_values_unique_value');
        });

        Schema::create('nocode_sequences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('app_key', 40);
            $table->string('entity', 40);
            $table->unsignedSmallInteger('year');
            $table->unsignedBigInteger('next')->default(1);
            $table->timestamps();

            $table->unique(['organization_id', 'app_key', 'entity', 'year'], 'nocode_sequences_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nocode_sequences');
        Schema::dropIfExists('nocode_values');
        Schema::dropIfExists('nocode_records');
    }
};
