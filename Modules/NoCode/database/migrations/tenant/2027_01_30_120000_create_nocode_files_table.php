<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VB-5c-2: papers (PDF or image) on no-code records, kept on the private
 * disk; a row says where, what and who added it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nocode_files', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->string('app_key', 40);
            $table->string('entity', 40);
            $table->ulid('record_id');
            $table->string('title', 150);
            $table->string('file_path', 255);
            $table->string('mime', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->ulid('uploaded_by');
            $table->timestamps();

            $table->index(['organization_id', 'record_id'], 'nocode_files_record_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nocode_files');
    }
};
