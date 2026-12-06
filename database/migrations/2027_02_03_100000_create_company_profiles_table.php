<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a company prints on its papers (BR-1): its own name, logo, address,
 * contacts, registration numbers and footer. One row per company.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_profiles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // A company or a personal workspace; its branches and departments print the same.
            $table->foreignUlid('organization_id')->unique()->constrained()->cascadeOnDelete();
            // Per language; empty = the company's own name.
            $table->json('name')->nullable();
            $table->json('address')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('website', 150)->nullable();
            // [{label, number}]: BIN, TIN, … as the country calls them.
            $table->json('registrations')->nullable();
            $table->json('footer')->nullable();
            $table->boolean('show_logo')->default(true);
            $table->string('logo_path')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->ulid('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_profiles');
    }
};
