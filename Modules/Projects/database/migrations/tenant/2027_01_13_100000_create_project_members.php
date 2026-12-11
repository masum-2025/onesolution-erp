<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * PJ-2: a project's team.
 *
 * - prj_members: who is on the project and as what: manager (runs this
 *   project's tasks and team), member (works on its tasks), viewer (reads).
 *   One row per person and project; a version for offline role changes and
 *   an op_id so a person added offline and sent twice is added once.
 * - Existing data: a project's manager becomes its team manager, everyone
 *   on one of its tasks a member. Nothing is lost; rolling back drops only
 *   the team.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prj_members', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('organization_id')->index();
            $table->foreignUlid('project_id')->constrained('prj_projects')->cascadeOnDelete();
            $table->ulid('user_id')->index();
            $table->string('role', 16);
            $table->ulid('added_by')->nullable();
            $table->string('op_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['project_id', 'user_id']);
            $table->unique(['project_id', 'op_id']);
        });

        $now = now();
        $seen = [];
        $rows = [];
        $add = function (string $organizationId, string $projectId, string $userId, string $role) use (&$seen, &$rows, $now): void {
            if (isset($seen[$projectId.'|'.$userId])) {
                return;
            }
            $seen[$projectId.'|'.$userId] = true;
            $rows[] = ['id' => (string) Str::ulid(), 'organization_id' => $organizationId, 'project_id' => $projectId, 'user_id' => $userId,
                'role' => $role, 'added_by' => null, 'op_id' => null, 'version' => 1, 'created_at' => $now, 'updated_at' => $now];
        };

        DB::table('prj_projects')->whereNotNull('manager_id')->orderBy('id')->select(['id', 'organization_id', 'manager_id'])
            ->each(fn ($project) => $add($project->organization_id, $project->id, $project->manager_id, 'manager'));
        DB::table('prj_task_assignees')->join('prj_tasks', 'prj_tasks.id', '=', 'prj_task_assignees.task_id')
            ->orderBy('prj_task_assignees.id')
            ->select(['prj_task_assignees.id', 'prj_tasks.organization_id', 'prj_tasks.project_id', 'prj_task_assignees.user_id'])
            ->each(fn ($row) => $add($row->organization_id, $row->project_id, $row->user_id, 'member'));

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('prj_members')->insert($chunk);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('prj_members');
    }
};
