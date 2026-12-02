<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VB-6d: a no-code app promoted to a code module. From then on the app is
 * offered to nobody, gets no new versions, and where it is installed it is
 * read-only until its records are moved into the module (VB-6d-2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_app_keys', function (Blueprint $table) {
            $table->unsignedInteger('promoted_version')->nullable()->after('claimed_by');
            $table->foreignUlid('promoted_by')->nullable()->after('promoted_version')->constrained('users')->nullOnDelete();
            $table->timestamp('promoted_at')->nullable()->after('promoted_by');
        });
    }

    public function down(): void
    {
        Schema::table('studio_app_keys', function (Blueprint $table) {
            $table->dropForeign(['promoted_by']);
            $table->dropColumn(['promoted_version', 'promoted_by', 'promoted_at']);
        });
    }
};
