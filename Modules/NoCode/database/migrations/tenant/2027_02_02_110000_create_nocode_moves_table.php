<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VB-6d-2: a company's records of a promoted no-code app moved into its
 * code module (nocode:move-to-code). One row per company and app, kept for
 * good; it also stops a second move. The no-code rows themselves are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nocode_moves', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('app_key', 40);
            $table->unsignedInteger('app_version');
            $table->json('counts');
            $table->string('reason', 500);
            $table->timestamp('created_at')->nullable();

            $table->unique(['organization_id', 'app_key'], 'nocode_moves_app_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nocode_moves');
    }
};
