<?php

namespace Modules\Projects\Http;

use App\Models\User;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Projects\Models\Member;
use Modules\Projects\Models\Milestone;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Models\TaskAssignee;
use Modules\Projects\Models\TaskItem;
use Modules\Projects\Models\TaskNote;
use Modules\Projects\Models\Template;
use Modules\Projects\Models\TemplateMilestone;
use Modules\Projects\Models\TemplateRole;
use Modules\Projects\Models\TemplateTask;
use Modules\Projects\Services\ProjectBook;

/**
 * API shapes of projects, tasks and templates. Names (people, units) are
 * read once per request; what the person may do is worked out here for
 * the screens (each endpoint checks again).
 */
class ProjectsPresenter
{
    /** @var array<string, Organization|null> */
    private array $units = [];

    /** @var array<string, string> */
    private array $names = [];

    /** @var array<string, string|null> The signed-in person's team role per project (PJ-2). */
    private array $roles = [];

    /** The request the roles were read for (a reused presenter must not keep another request's roles). */
    private ?int $rolesRequest = null;

    /**
     * Remember the signed-in person's team roles for a list of projects.
     *
     * @param  Collection<int, Project>  $projects
     */
    public function loadRoles(Collection $projects): void
    {
        $user = auth()->user();
        if ($this->rolesRequest !== spl_object_id(request())) {
            $this->roles = [];
            $this->rolesRequest = spl_object_id(request());
        }
        $missing = $projects->reject(fn (Project $project) => array_key_exists($project->getKey(), $this->roles));
        if ($user === null || $missing->isEmpty()) {
            return;
        }
        foreach ($missing->groupBy('organization_id') as $organizationId => $group) {
            $found = Member::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)
                ->whereIn('project_id', $group->map(fn (Project $project) => $project->getKey())->all())->where('user_id', $user->getKey())->pluck('role', 'project_id')->all();
            foreach ($group as $project) {
                $this->roles[$project->getKey()] = $found[$project->getKey()] ?? null;
            }
        }
    }

    /** The signed-in person's role on the project's team, if any. */
    public function roleOf(Project $project): ?string
    {
        $this->loadRoles(collect([$project]));

        return $this->roles[$project->getKey()] ?? null;
    }

    /** Runs the project's tasks: projects.manage there, or its team manager who works on projects. */
    private function runsTasks(Organization $unit, Project $project): bool
    {
        return Gate::allows('projects.manage', $unit)
            || ($this->roleOf($project) === Member::MANAGER && Gate::allows('projects.work', $unit));
    }

    /**
     * Remember people's names for a list.
     *
     * @param  list<string|null>  $ids
     */
    public function loadNames(array $ids): void
    {
        $missing = array_values(array_diff(array_unique(array_filter($ids)), array_keys($this->names)));
        if ($missing !== []) {
            $this->names += User::query()->whereKey($missing)->pluck('name', 'id')->all();
        }
    }

    /**
     * @param  array{total?: int, done?: int, overdue?: int}  $counts
     * @return array<string, mixed>
     */
    public function project(Project $project, array $counts, CarbonImmutable $today): array
    {
        $unit = $this->unit($project->organization_id);
        $writes = $unit !== null && app(CurrentContext::class)->canWriteTo($unit->getKey());
        $manages = $writes && Gate::allows('projects.manage', $unit);
        $runs = $writes && $this->runsTasks($unit, $project);
        $this->loadNames([$project->manager_id]);

        return [
            'id' => $project->getKey(),
            'code' => $project->code,
            'name' => $project->name,
            'unit' => ['id' => $project->organization_id, 'name' => $unit?->displayName(), 'type' => $unit?->type->value],
            'client' => ['contact_id' => $project->client_contact_id, 'name' => $project->client_name],
            'service' => $project->service,
            // PJ-4: the template it was made from, and that template's version then.
            'template' => $project->template_id === null ? null : ['id' => $project->template_id, 'version' => $project->template_version],
            'manager' => $project->manager_id === null ? null : ['id' => $project->manager_id, 'name' => $this->names[$project->manager_id] ?? null],
            'status' => $project->status,
            'status_reason' => $project->status_reason,
            'starts_on' => $project->starts_on?->toDateString(),
            'due_on' => $project->due_on?->toDateString(),
            'finished_on' => $project->finished_on?->toDateString(),
            // Past its due day and still open.
            'late' => $project->isOpen() && $project->due_on !== null && $project->due_on->lt($today),
            'description' => $project->description,
            'tasks' => ['total' => $counts['total'] ?? 0, 'done' => $counts['done'] ?? 0, 'overdue' => $counts['overdue'] ?? 0],
            // Opened from a connected client's renewal request: the answer and the result go back over it.
            'connected' => $project->connection_id !== null,
            'version' => $project->version,
            // The signed-in person's place on the team (manager, member, viewer or none).
            'my_role' => $this->roleOf($project),
            'can' => [
                'edit' => $manages && $project->isOpen(),
                'tasks' => $runs && $project->isOpen(),
                // PJ-2: add, change and remove the team.
                'team' => $runs && $project->isOpen(),
                'send_result' => $manages && $project->connection_id !== null && $project->status !== Project::CANCELLED,
                'steps' => $manages ? $this->steps($project) : [],
                // PJ-7: sees the budget (projects.bill or payroll.view; it shows what people cost).
                'budget' => $unit !== null && (Gate::allows('projects.bill', $unit) || Gate::allows('payroll.view', $unit)),
            ],
        ];
    }

    /**
     * @param  Collection<int, TaskAssignee>  $people
     * @return array<string, mixed>
     */
    public function task(Task $task, Collection $people, Project $project, CarbonImmutable $today, ?User $viewer): array
    {
        $unit = $this->unit($task->organization_id);
        $writes = $unit !== null && app(CurrentContext::class)->canWriteTo($unit->getKey()) && $project->isOpen();
        $manages = $writes && $this->runsTasks($unit, $project);
        $mine = $viewer !== null && $people->contains('user_id', $viewer->getKey());
        $this->loadNames([...$people->pluck('user_id')->all(), $task->done_by]);

        return [
            'id' => $task->getKey(),
            'project_id' => $task->project_id,
            'title' => $task->title,
            'description' => $task->description,
            'status' => $task->status,
            'priority' => $task->priority,
            'starts_on' => $task->starts_on?->toDateString(),
            'due_on' => $task->due_on?->toDateString(),
            'overdue' => $task->status !== Task::DONE && $task->due_on !== null && $task->due_on->lt($today),
            'sort_order' => $task->sort_order,
            'milestone_id' => $task->milestone_id,
            // The checklist's "3/5" (PJ-1).
            'checklist' => ['total' => $task->items_total ?? 0, 'done' => $task->items_done ?? 0],
            'people' => $people->map(fn (TaskAssignee $person) => ['id' => $person->user_id, 'name' => $this->names[$person->user_id] ?? null, 'lead' => $person->is_lead])->values(),
            'mine' => $mine,
            'done_at' => $task->done_at?->toIso8601String(),
            'done_by' => $task->done_by === null ? null : ($this->names[$task->done_by] ?? null),
            'version' => $task->version,
            'can' => [
                'edit' => $manages,
                'assign' => $manages,
                // Its people (projects.work) or a manager.
                'move' => $manages || ($writes && $mine && Gate::allows('projects.work', $unit)),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function note(TaskNote $note): array
    {
        $this->loadNames([$note->user_id]);

        return ['id' => $note->getKey(), 'body' => $note->body, 'by' => $this->names[$note->user_id] ?? null, 'at' => $note->created_at?->toIso8601String()];
    }

    /**
     * @return array<string, mixed>
     */
    public function item(TaskItem $item): array
    {
        $this->loadNames([$item->done_by]);

        return [
            'id' => $item->getKey(),
            'title' => $item->title,
            'done' => $item->done_at !== null,
            'done_at' => $item->done_at?->toIso8601String(),
            'done_by' => $item->done_by === null ? null : ($this->names[$item->done_by] ?? null),
            'sort_order' => $item->sort_order,
            'version' => $item->version,
        ];
    }

    /**
     * A template; with its parts when opened: steps (checklist, milestone),
     * and for a project template (PJ-4) its milestones and team roles.
     *
     * @param  Collection<int, TemplateTask>|null  $steps
     * @param  Collection<int, TemplateMilestone>|null  $milestones
     * @param  Collection<int, TemplateRole>|null  $roles
     * @return array<string, mixed>
     */
    public function template(Template $template, Organization $at, ?Collection $steps = null, ?Collection $milestones = null, ?Collection $roles = null): array
    {
        $own = $template->organization_id === $at->getKey();

        return [
            'id' => $template->getKey(),
            'name' => $template->textIn('name'),
            'names' => $template->texts('name'),
            'service' => $template->service,
            'is_active' => $template->is_active,
            'own' => $own,
            'kept_by' => $own ? null : $this->unit($template->organization_id)?->displayName(),
            'version' => $template->version,
            'kind' => $template->kind ?? Template::TASKS,
            'planned_days' => $template->planned_days,
            'steps' => $steps?->map(fn (TemplateTask $step) => [
                'title' => $step->textIn('title'), 'titles' => $step->texts('title'), 'due_after_days' => $step->due_after_days,
                'priority' => $step->priority ?? 'normal',
                'checklist' => $step->checklistIn(),
                'checklists' => $step->checklist ?? [],
                'milestone' => $step->milestone_no,
            ])->values(),
            'milestones' => $milestones?->map(fn (TemplateMilestone $milestone) => [
                'title' => $milestone->textIn('title'), 'titles' => $milestone->texts('title'),
                'due_after_days' => $milestone->due_after_days, 'share_bp' => $milestone->share_bp,
            ])->values(),
            'roles' => $roles?->map(fn (TemplateRole $role) => [
                'role' => $role->role, 'label' => $role->texts('label') === [] ? null : $role->textIn('label'), 'labels' => $role->texts('label'), 'people' => $role->people,
            ])->values(),
        ];
    }

    /**
     * The team, managers first (PJ-2).
     *
     * @param  Collection<int, Member>  $members
     * @param  array<string, int>  $openTasks
     * @return list<array<string, mixed>>
     */
    public function team(Project $project, Collection $members, array $openTasks, bool $changes): array
    {
        $this->loadNames($members->pluck('user_id')->all());
        $order = array_flip(Member::ROLES);

        return $members->sortBy(fn (Member $member) => [$order[$member->role] ?? 9, mb_strtolower($this->names[$member->user_id] ?? '')])
            ->map(fn (Member $member) => $this->member($project, $member, $openTasks[$member->user_id] ?? 0, $changes))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function member(Project $project, Member $member, int $openTasks, bool $changes): array
    {
        $this->loadNames([$member->user_id]);
        // The project's manager stays; someone with open tasks keeps them until they go to someone else.
        $isProjectManager = $member->user_id === $project->manager_id;

        return [
            'id' => $member->getKey(),
            'user_id' => $member->user_id,
            'name' => $this->names[$member->user_id] ?? null,
            'role' => $member->role,
            'open_tasks' => $openTasks,
            'project_manager' => $isProjectManager,
            'version' => $member->version,
            'can' => [
                'change' => $changes && ! $isProjectManager,
                'remove' => $changes && ! $isProjectManager && $openTasks === 0,
            ],
        ];
    }

    /**
     * A milestone (PJ-3) with its progress. The amount and the invoice only
     * for who sees the project's money (projects.view); who runs the
     * project's tasks changes it while the project is open and it is not
     * billed; billing needs the billing rights ($bills).
     *
     * @param  array{total?: int, done?: int}  $progress
     * @return array<string, mixed>
     */
    public function milestone(Project $project, Milestone $milestone, array $progress, CarbonImmutable $today, bool $bills): array
    {
        $unit = $this->unit($project->organization_id);
        $money = $unit !== null && Gate::allows('projects.view', $unit);
        $manages = $unit !== null && $project->isOpen() && ! $milestone->isBilled()
            && app(CurrentContext::class)->canWriteTo($unit->getKey()) && $this->runsTasks($unit, $project);

        return [
            'id' => $milestone->getKey(),
            'project_id' => $milestone->project_id,
            'title' => $milestone->title,
            'due_on' => $milestone->due_on?->toDateString(),
            'late' => $milestone->status === Milestone::OPEN && $milestone->due_on !== null && $milestone->due_on->lt($today),
            'status' => $milestone->status,
            'amount_minor' => $money ? $milestone->amount_minor : null,
            'currency_code' => $money ? $milestone->currency_code : null,
            'invoice_id' => $money ? $milestone->invoice_id : null,
            'billed_at' => $milestone->billed_at?->toIso8601String(),
            'done_at' => $milestone->done_at?->toIso8601String(),
            'progress' => ['total' => $progress['total'] ?? 0, 'done' => $progress['done'] ?? 0],
            'version' => $milestone->version,
            'can' => [
                'edit' => $manages,
                'mark' => $manages,
                'remove' => $manages,
                'bill' => $bills && ! $milestone->isBilled() && $milestone->amount_minor > 0,
            ],
        ];
    }

    /**
     * The steps a manager may take from the project's status.
     *
     * @return list<string>
     */
    private function steps(Project $project): array
    {
        return array_keys(array_filter(ProjectBook::STEPS, fn (array $step) => in_array($project->status, $step[0], true)));
    }

    private function unit(string $id): ?Organization
    {
        if (! array_key_exists($id, $this->units)) {
            $this->units[$id] = Organization::query()->find($id);
        }

        return $this->units[$id];
    }
}
