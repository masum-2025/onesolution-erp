<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VB-5b-2: approval decisions on no-code records (maker-checker), one row
 * per decision (approved, turned down, or approved on sending within the
 * limit rule), written in the step's transaction and never changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nocode_decisions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('app_key', 40);
            $table->string('entity', 40);
            $table->ulid('record_id');
            $table->string('step', 40);
            $table->string('outcome', 20);
            $table->string('from_status', 40);
            $table->string('to_status', 40);
            $table->string('note', 500)->nullable();
            $table->ulid('decided_by');
            $table->timestamp('created_at')->nullable();

            $table->index(['organization_id', 'record_id'], 'nocode_decisions_record_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nocode_decisions');
    }
};
