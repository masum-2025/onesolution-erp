<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PJ-7: a purchase order may be "for a project" (chosen through Projects'
 * ProjectChoices contract); from approval on it counts as the project's
 * actual cost. No link to Projects' tables: only its id is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pro_orders', function (Blueprint $table) {
            $table->ulid('project_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('pro_orders', function (Blueprint $table) {
            $table->dropIndex(['project_id']);
            $table->dropColumn('project_id');
        });
    }
};
