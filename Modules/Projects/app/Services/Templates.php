<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\Member;
use Modules\Projects\Models\Milestone;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Models\TaskItem;
use Modules\Projects\Models\Template;
use Modules\Projects\Models\TemplateMilestone;
use Modules\Projects\Models\TemplateRole;
use Modules\Projects\Models\TemplateTask;

/**
 * Templates (e.g. "BSCI audit"). A task template is a list of usual steps,
 * each due some days after the start, each with its checklist. A project
 * template (PJ-4) is a whole project's shape: steps, milestones (days after
 * the start, a share of the price), the team's roles and how long it runs.
 * Kept by a group (for all its companies) or a company; used at it and
 * below; switched off, never removed. Saving replaces its parts and moves
 * its version; projects made from it keep their own tasks and remember the
 * version they came from.
 */
class Templates
{
    public function __construct(
        private Workplace $place,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * @return Collection<int, Template>
     */
    public function usableAt(Organization $unit, bool $all = false, ?string $kind = null): Collection
    {
        if (in_array($unit->type, [OrganizationType::Company, OrganizationType::Branch], true)) {
            $this->addStarters($this->place->companyOf($unit));
        }

        return $this->place->query(Template::class, $unit, $this->place->templateOwners($unit))
            ->when(! $all, fn ($query) => $query->where('is_active', true))
            ->when($kind !== null, fn ($query) => $query->where('kind', $kind))
            ->get()->sortBy(fn (Template $template) => mb_strtolower($template->textIn('name')))->values();
    }

    public function find(Organization $unit, string $id): Template
    {
        return $this->place->query(Template::class, $unit, $this->place->templateOwners($unit))->whereKey($id)->first()
            ?? throw ProjectsException::templateNotFound();
    }

    /**
     * @return Collection<int, TemplateTask>
     */
    public function steps(Template $template): Collection
    {
        return TemplateTask::inTenantOf($template->organization_id)->withoutGlobalScope(OrganizationScope::class)
            ->where('template_id', $template->getKey())->orderBy('sort_order')->get();
    }

    /**
     * @return Collection<int, TemplateMilestone>
     */
    public function milestones(Template $template): Collection
    {
        return TemplateMilestone::inTenantOf($template->organization_id)->withoutGlobalScope(OrganizationScope::class)
            ->where('template_id', $template->getKey())->orderBy('sort_order')->get();
    }

    /**
     * @return Collection<int, TemplateRole>
     */
    public function roles(Template $template): Collection
    {
        return TemplateRole::inTenantOf($template->organization_id)->withoutGlobalScope(OrganizationScope::class)
            ->where('template_id', $template->getKey())->orderBy('sort_order')->get();
    }

    /**
     * @param  array{kind?: string, name: array<string, string>, service?: string|null, is_active?: bool, base_version?: int, planned_days?: int|null, steps: list<array<string, mixed>>, milestones?: list<array<string, mixed>>, roles?: list<array<string, mixed>>}  $data
     */
    public function save(Organization $owner, ?Template $template, array $data, ?User $actor): Template
    {
        $this->assertOwner($owner, $template);
        $kind = $template?->kind ?? ($data['kind'] ?? Template::TASKS);
        $this->checkShape($owner, $kind, $data);

        return $this->place->transaction($owner, function () use ($owner, $template, $kind, $data, $actor) {
            $new = $template === null;
            if (! $new) {
                $template = $this->lockedTemplate($owner, $template, (int) ($data['base_version'] ?? 0));
            }
            $template ??= new Template(['organization_id' => $owner->getKey(), 'version' => 0, 'kind' => $kind]);
            $old = $new ? [] : $this->values($template);
            $template->fill(array_intersect_key($data, array_flip(['service', 'is_active'])));
            if ($kind === Template::PROJECT && array_key_exists('planned_days', $data)) {
                $template->planned_days = $data['planned_days'];
            }
            $template->putTexts('name', $data['name']);
            $template->version = ($template->version ?? 0) + 1;
            $template->save();

            $this->writeParts($owner, $template, $data['steps'], $data['milestones'] ?? [], $data['roles'] ?? []);

            $this->audit->record($new ? 'projects.template_added' : 'projects.template_changed', $template, old: $old,
                new: [...$this->values($template), 'steps' => count($data['steps']), 'milestones' => count($data['milestones'] ?? []), 'roles' => count($data['roles'] ?? [])],
                actor: $actor, organizationId: $owner->getKey());

            return $template;
        });
    }

    /**
     * "Save this project as a template": a project template at its company
     * with the project's tasks (and their checklists), milestones (their
     * share of the total), team roles and length, all counted from its start.
     *
     * @param  array<string, string>  $name
     */
    public function fromProject(Organization $company, Project $project, array $name, User $actor): Template
    {
        $start = $project->starts_on;
        $days = fn ($date) => $date === null ? 0 : max(0, min(3650, (int) $start->diffInDays($date, false)));
        $locale = app()->getLocale();
        $text = fn (string $value) => array_filter(['en' => $value, $locale => $value]);

        $milestones = Milestone::inTenantOf($project->organization_id)->withoutGlobalScope(OrganizationScope::class)
            ->where('project_id', $project->getKey())->get()
            ->sortBy(fn (Milestone $milestone) => [$milestone->due_on === null ? 1 : 0, $milestone->due_on?->toDateString() ?? ''])->values();
        $total = (int) $milestones->sum('amount_minor');
        $numbers = $milestones->mapWithKeys(fn (Milestone $milestone, int $index) => [$milestone->getKey() => $index + 1])->all();
        $tasks = Task::inTenantOf($project->organization_id)->withoutGlobalScope(OrganizationScope::class)
            ->where('project_id', $project->getKey())->orderBy('sort_order')->orderBy('id')->get();
        $items = TaskItem::inTenantOf($project->organization_id)->withoutGlobalScope(OrganizationScope::class)
            ->whereIn('task_id', $tasks->modelKeys())->orderBy('sort_order')->get()->groupBy('task_id');
        $team = Member::inTenantOf($project->organization_id)->withoutGlobalScope(OrganizationScope::class)
            ->where('project_id', $project->getKey())->get()->countBy('role');

        $shares = $milestones->map(fn (Milestone $milestone) => $total > 0 ? intdiv($milestone->amount_minor * 10000, $total) : 0)->all();
        if ($total > 0 && $shares !== []) {
            // Whole basis points: the last one takes what rounding left, so they add up to 100 %.
            $shares[count($shares) - 1] += 10000 - array_sum($shares);
        }

        return $this->save($company, null, [
            'kind' => Template::PROJECT,
            'name' => $name,
            'service' => $project->service,
            'planned_days' => $project->due_on === null ? null : max(1, $days($project->due_on)),
            'steps' => $tasks->isEmpty() ? [['title' => $text((string) $project->name), 'due_after_days' => 0]] : $tasks->map(fn (Task $task) => [
                'title' => $text($task->title),
                'due_after_days' => $days($task->due_on),
                'priority' => $task->priority,
                'checklist' => $items->get($task->getKey(), collect())->map(fn (TaskItem $item) => $text($item->title))->values()->all(),
                'milestone' => $task->milestone_id === null ? null : ($numbers[$task->milestone_id] ?? null),
            ])->values()->all(),
            'milestones' => $milestones->map(fn (Milestone $milestone, int $index) => [
                'title' => $text($milestone->title),
                'due_after_days' => $days($milestone->due_on),
                'share_bp' => $shares[$index],
            ])->values()->all(),
            'roles' => collect(Member::ROLES)->filter(fn (string $role) => ($team[$role] ?? 0) > 0)
                ->map(fn (string $role) => ['role' => $role, 'people' => min(50, $team[$role])])->values()->all(),
        ], $actor);
    }

    /**
     * A project's task kept as one more step of a template (its checklist too),
     * due as many days after the start as it is in the project.
     */
    public function addStep(Organization $owner, Template $template, int $baseVersion, Project $project, Task $task, User $actor): Template
    {
        $this->assertOwner($owner, $template);
        $locale = app()->getLocale();
        $text = fn (string $value) => array_filter(['en' => $value, $locale => $value]);
        $checklist = TaskItem::inTenantOf($task->organization_id)->withoutGlobalScope(OrganizationScope::class)
            ->where('task_id', $task->getKey())->orderBy('sort_order')->pluck('title')->map($text)->values()->all();
        $this->checkChecklist($owner, $checklist);

        return $this->place->transaction($owner, function () use ($owner, $template, $baseVersion, $project, $task, $text, $checklist, $actor) {
            $template = $this->lockedTemplate($owner, $template, $baseVersion);
            $count = $this->steps($template)->count();
            $max = (int) $this->rules->get('projects.max_template_tasks', $this->contexts->forOrganization($owner));
            if ($count >= $max) {
                throw ProjectsException::tooManyTemplateSteps($max);
            }
            $step = new TemplateTask([
                'organization_id' => $owner->getKey(),
                'template_id' => $template->getKey(),
                'sort_order' => $count + 1,
                'due_after_days' => $task->due_on === null ? 0 : max(0, min(3650, (int) $project->starts_on->diffInDays($task->due_on, false))),
                'priority' => $task->priority,
                'checklist' => $checklist === [] ? null : $checklist,
            ]);
            $step->putTexts('title', $text($task->title));
            $step->save();
            $template->version++;
            $template->save();
            $this->audit->record('projects.template_changed', $template, new: [...$this->values($template), 'step_added' => $task->title],
                actor: $actor, organizationId: $owner->getKey());

            return $template;
        });
    }

    /**
     * The starter project templates (PJ-4c) the company's rule offers and it
     * does not have yet, copied as its own (once each; never changed after).
     */
    public function addStarters(Organization $company): void
    {
        $wanted = (array) $this->rules->get('projects.starter_templates', $this->contexts->forOrganization($company));
        if ($wanted === []) {
            return;
        }
        $have = $this->place->query(Template::class, $company, [$company->getKey()])->whereNotNull('starter_key')->pluck('starter_key')->all();
        $missing = array_filter(require module_path('Projects', 'database/data/project-templates.php'),
            fn (array $starter) => in_array($starter['key'], $wanted, true) && ! in_array($starter['key'], $have, true));
        foreach ($missing as $starter) {
            try {
                $this->place->transaction($company, function () use ($company, $starter) {
                    $template = $this->save($company, null, [
                        'kind' => Template::PROJECT,
                        'name' => $starter['name'],
                        'service' => $starter['service'] ?? null,
                        'planned_days' => $starter['planned_days'] ?? null,
                        'milestones' => array_map(fn (array $row) => ['title' => $row[0], 'due_after_days' => $row[1], 'share_bp' => $row[2]], $starter['milestones'] ?? []),
                        'roles' => array_map(fn (array $row) => ['role' => $row[0], 'label' => $row[1], 'people' => $row[2]], $starter['roles'] ?? []),
                        'steps' => array_map(fn (array $row) => ['title' => $row[0], 'due_after_days' => $row[1], 'priority' => $row[2], 'milestone' => $row[3], 'checklist' => $row[4]], $starter['steps']),
                    ], null);
                    $template->forceFill(['starter_key' => $starter['key']])->save();
                });
            } catch (UniqueConstraintViolationException) {
                // Copied at the same moment by another request: once is enough.
            }
        }
    }

    private function assertOwner(Organization $owner, ?Template $template): void
    {
        if (! in_array($owner->type, [OrganizationType::Group, OrganizationType::Company], true)) {
            throw ProjectsException::notTemplateOwner();
        }
        if ($template !== null && $template->organization_id !== $owner->getKey()) {
            // Kept by a unit above: changed there.
            throw ProjectsException::notTemplateOwner();
        }
    }

    private function lockedTemplate(Organization $owner, Template $template, int $baseVersion): Template
    {
        $fresh = $this->place->query(Template::class, $owner, [$owner->getKey()])->whereKey($template->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $baseVersion) {
            throw ProjectsException::versionConflict();
        }

        return $fresh;
    }

    /**
     * Milestones and roles only in a project template; a step's milestone is
     * one of the template's; shares add up to at most 100 %; the limits.
     *
     * @param  array<string, mixed>  $data
     */
    private function checkShape(Organization $owner, string $kind, array $data): void
    {
        $milestones = $data['milestones'] ?? [];
        if ($kind !== Template::PROJECT && ($milestones !== [] || ($data['roles'] ?? []) !== []
            || collect($data['steps'])->contains(fn (array $step) => ($step['milestone'] ?? null) !== null))) {
            throw ProjectsException::notProjectTemplate();
        }
        $max = (int) $this->rules->get('projects.max_template_tasks', $this->contexts->forOrganization($owner));
        if (count($data['steps']) > $max) {
            throw ProjectsException::tooManyTemplateSteps($max);
        }
        $maxMilestones = (int) $this->rules->get('projects.max_milestones', $this->contexts->forOrganization($owner));
        if (count($milestones) > $maxMilestones) {
            throw ProjectsException::tooManyMilestones($maxMilestones);
        }
        if (array_sum(array_map(fn (array $milestone) => (int) ($milestone['share_bp'] ?? 0), $milestones)) > 10000) {
            throw ProjectsException::sharesOver();
        }
        foreach ($data['steps'] as $index => $step) {
            $number = $step['milestone'] ?? null;
            if ($number !== null && ($number < 1 || $number > count($milestones))) {
                throw ProjectsException::stepMilestone($index);
            }
            $this->checkChecklist($owner, $step['checklist'] ?? []);
        }
    }

    /**
     * @param  list<array<string, string>>  $checklist
     */
    private function checkChecklist(Organization $owner, array $checklist): void
    {
        $max = (int) $this->rules->get('projects.max_checklist_items', $this->contexts->forOrganization($owner));
        if (count($checklist) > $max) {
            throw ProjectsException::tooManyItems($max);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @param  list<array<string, mixed>>  $milestones
     * @param  list<array<string, mixed>>  $roles
     */
    private function writeParts(Organization $owner, Template $template, array $steps, array $milestones, array $roles): void
    {
        foreach ([TemplateTask::class, TemplateMilestone::class, TemplateRole::class] as $model) {
            $this->place->query($model, $owner, [$owner->getKey()])->where('template_id', $template->getKey())->delete();
        }
        $base = ['organization_id' => $owner->getKey(), 'template_id' => $template->getKey()];
        foreach (array_values($steps) as $index => $step) {
            $checklist = array_values(array_map(fn (array $texts) => array_filter($texts, fn ($text) => $text !== null && $text !== ''), $step['checklist'] ?? []));
            $row = new TemplateTask([...$base, 'sort_order' => $index + 1, 'due_after_days' => (int) $step['due_after_days'],
                'priority' => $step['priority'] ?? 'normal', 'checklist' => $checklist === [] ? null : $checklist, 'milestone_no' => $step['milestone'] ?? null]);
            $row->putTexts('title', $step['title']);
            $row->save();
        }
        foreach (array_values($milestones) as $index => $milestone) {
            $row = new TemplateMilestone([...$base, 'sort_order' => $index + 1, 'due_after_days' => (int) $milestone['due_after_days'], 'share_bp' => (int) ($milestone['share_bp'] ?? 0)]);
            $row->putTexts('title', $milestone['title']);
            $row->save();
        }
        foreach (array_values($roles) as $index => $role) {
            $row = new TemplateRole([...$base, 'sort_order' => $index + 1, 'role' => $role['role'], 'people' => (int) ($role['people'] ?? 1)]);
            $row->putTexts('label', $role['label'] ?? null);
            $row->save();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function values(Template $template): array
    {
        return ['name' => $template->texts('name'), 'kind' => $template->kind, 'service' => $template->service, 'is_active' => $template->is_active, 'planned_days' => $template->planned_days];
    }
}
