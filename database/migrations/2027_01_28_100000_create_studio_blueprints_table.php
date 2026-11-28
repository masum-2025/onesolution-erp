<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * VB-3a: the module Studio's blueprints (the platform's own, kept by the
 * house partner). A blueprint is only data: checked, previewed, downloaded,
 * and turned into module code on a developer machine; never run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_blueprints', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('partner_id')->constrained('partners')->cascadeOnDelete();
            $table->string('key', 31);
            $table->json('name');
            // Text, not JSON: MySQL's JSON type reorders object keys, and a blueprint's order matters (fields, the first state).
            $table->longText('blueprint');
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('generated_at')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['partner_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_blueprints');
    }
};
