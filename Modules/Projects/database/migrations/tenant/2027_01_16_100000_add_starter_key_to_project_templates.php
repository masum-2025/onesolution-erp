<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PJ-4c: a template copied from a starter (database/data/project-templates.php)
 * remembers which, so each starter is copied into a company once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prj_templates', function (Blueprint $table) {
            $table->string('starter_key', 40)->nullable();
            $table->unique(['organization_id', 'starter_key']);
        });
    }

    public function down(): void
    {
        Schema::table('prj_templates', function (Blueprint $table) {
            $table->dropUnique(['organization_id', 'starter_key']);
            $table->dropColumn('starter_key');
        });
    }
};
