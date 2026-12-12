<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PJ-4: full project templates.
 *
 * - prj_templates.kind: "tasks" (a list of usual steps, as before; every
 *   existing template stays one) or "project" (a whole project's shape);
 *   planned_days: how long such a project usually runs.
 * - prj_template_tasks: a step's priority, its checklist (a list of texts
 *   per language) and, in a project template, the milestone it belongs to
 *   (the milestone's place in the template, from 1).
 * - prj_template_milestones: a project template's milestones, some days
 *   after the start, each a share of the price in basis points (1/100 %).
 * - prj_template_roles: the team a project template needs (role, a label
 *   like "Auditor", how many people); the screen asks who fills them.
 * - prj_projects.template_version: the template's version the project was
 *   made from (changing a template never changes running projects).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prj_templates', function (Blueprint $table) {
            $table->string('kind', 16)->default('tasks');
            $table->unsignedSmallInteger('planned_days')->nullable();
        });

        Schema::table('prj_template_tasks', function (Blueprint $table) {
            $table->string('priority', 16)->default('normal');
            $table->json('checklist')->nullable();
            $table->unsignedSmallInteger('milestone_no')->nullable();
        });

        Schema::create('prj_template_milestones', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->foreignUlid('template_id')->constrained('prj_templates')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order');
            $table->json('title');
            $table->unsignedSmallInteger('due_after_days')->default(0);
            $table->unsignedSmallInteger('share_bp')->default(0);
            $table->timestamps();
            $table->index(['template_id', 'sort_order']);
        });

        Schema::create('prj_template_roles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->foreignUlid('template_id')->constrained('prj_templates')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order');
            $table->string('role', 16);
            $table->json('label')->nullable();
            $table->unsignedTinyInteger('people')->default(1);
            $table->timestamps();
            $table->index(['template_id', 'sort_order']);
        });

        Schema::table('prj_projects', function (Blueprint $table) {
            $table->unsignedInteger('template_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('prj_projects', function (Blueprint $table) {
            $table->dropColumn('template_version');
        });
        Schema::dropIfExists('prj_template_roles');
        Schema::dropIfExists('prj_template_milestones');
        Schema::table('prj_template_tasks', function (Blueprint $table) {
            $table->dropColumn(['priority', 'checklist', 'milestone_no']);
        });
        Schema::table('prj_templates', function (Blueprint $table) {
            $table->dropColumn(['kind', 'planned_days']);
        });
    }
};
