<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDU-4a: a document issued for something of another module names it in
 * `ref` (an admit card: "exam:{exam id}"), so a student keeps one valid
 * admit card per exam and printing a section again gives the same cards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('edu_documents', function (Blueprint $table) {
            $table->string('ref', 40)->nullable()->after('kind');
            $table->index(['organization_id', 'ref', 'student_id'], 'edu_documents_ref_index');
        });
    }

    public function down(): void
    {
        Schema::table('edu_documents', function (Blueprint $table) {
            $table->dropIndex('edu_documents_ref_index');
            $table->dropColumn('ref');
        });
    }
};
