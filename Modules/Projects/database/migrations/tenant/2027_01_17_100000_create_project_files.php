<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PJ-5: files on a project and its tasks.
 *
 * - prj_files: a file kept on the private disk (never public), opened only
 *   through a short signed link. On the project, or on one of its tasks
 *   (task_id). A client sees it in the portal only when it is shared with
 *   the client. A version for offline changes, an op_id so an upload sent
 *   twice is kept once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prj_files', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->foreignUlid('project_id')->constrained('prj_projects')->cascadeOnDelete();
            $table->ulid('task_id')->nullable()->index();
            $table->string('title', 150);
            $table->string('file_path', 255);
            $table->string('mime', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->boolean('shared_with_client')->default(false);
            $table->ulid('uploaded_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['project_id', 'created_at']);
            $table->unique(['project_id', 'op_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prj_files');
    }
};
