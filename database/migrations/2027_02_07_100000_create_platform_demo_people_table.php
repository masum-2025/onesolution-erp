<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SHOW-5h: whom a demo can be seen as (the owner, a teacher, an accountant…): one demo
 * person per role, picked when the demos are prepared. Central (platform) data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_demo_people', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('demo_id')->constrained('platform_demos')->cascadeOnDelete();
            $table->foreignUlid('membership_id')->constrained('organization_user')->cascadeOnDelete();
            // Where its label comes from: the role (translatable), else the membership type.
            $table->foreignUlid('role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->string('kind', 10);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_shown')->default(true);
            $table->timestamps();
            $table->unique(['demo_id', 'membership_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_demo_people');
    }
};
