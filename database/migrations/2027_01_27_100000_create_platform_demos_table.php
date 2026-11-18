<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * RELEASE-2: the public product demos. One row per product (a sector key such
 * as "school" or "hospital"): which demo company it opens and the read-only
 * visitor account it signs in as. Demo accounts can look but never change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_demos', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('product', 40)->unique();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            // A demo account: it may read everything its memberships allow, and write nothing.
            $table->boolean('is_demo')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_demo');
        });
        Schema::dropIfExists('platform_demos');
    }
};
