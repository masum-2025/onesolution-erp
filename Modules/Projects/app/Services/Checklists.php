<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Models\TaskItem;

/**
 * A task's checklist (PJ-1): the small steps of the task, in order, ticked
 * off by the task's people or a manager. Items change only while the
 * project is open. A change carries the item's version seen; an item made
 * offline carries an op_id (the same op_id again is the same item). The
 * task keeps the counts for its card ("3/5"); a task with open items may
 * not be marked done when the rule projects.done_needs_checklist is on.
 */
class Checklists
{
    public function __construct(
        private Workplace $place,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * @return Collection<int, TaskItem>
     */
    public function of(Task $task): Collection
    {
        return $this->query($task->organization_id)->where('task_id', $task->getKey())
            ->orderBy('sort_order')->orderBy('created_at')->get();
    }

    public function find(Task $task, string $id): TaskItem
    {
        return $this->query($task->organization_id)->where('task_id', $task->getKey())->whereKey($id)->first()
            ?? throw ProjectsException::itemNotFound();
    }

    public function add(Project $project, Task $task, string $title, ?string $opId, User $actor): TaskItem
    {
        $unit = Organization::query()->findOrFail($task->organization_id);

        return $this->place->transaction($unit, function () use ($unit, $project, $task, $title, $opId, $actor) {
            $this->openProject($project);
            $task = $this->lockedTask($task);
            if ($opId !== null && $opId !== '') {
                $existing = $this->query($task->organization_id)->where('task_id', $task->getKey())->where('op_id', $opId)->first();
                if ($existing !== null) {
                    return $existing;
                }
            }
            $max = (int) $this->rules->get('projects.max_checklist_items', $this->contexts->forOrganization($unit));
            $items = $this->query($task->organization_id)->where('task_id', $task->getKey());
            if ((clone $items)->count() >= $max) {
                throw ProjectsException::tooManyItems($max);
            }
            $item = $this->query($task->organization_id)->create([
                'organization_id' => $task->organization_id,
                'task_id' => $task->getKey(),
                'title' => $title,
                'sort_order' => (int) (clone $items)->max('sort_order') + 1,
                'op_id' => $opId ?: null,
                'created_by' => $actor->getKey(),
                'version' => 1,
            ]);
            $this->recount($task);

            return $item;
        });
    }

    /**
     * A new title, ticked or not.
     *
     * @param  array{title?: string, done?: bool}  $data
     */
    public function change(Project $project, Task $task, TaskItem $item, int $baseVersion, array $data, User $actor): TaskItem
    {
        $unit = Organization::query()->findOrFail($task->organization_id);

        return $this->place->transaction($unit, function () use ($project, $task, $item, $baseVersion, $data, $actor) {
            $this->openProject($project);
            $task = $this->lockedTask($task);
            $item = $this->lockedItem($item, $baseVersion);
            if (array_key_exists('title', $data)) {
                $item->title = $data['title'];
            }
            if (array_key_exists('done', $data) && $data['done'] !== ($item->done_at !== null)) {
                $item->done_at = $data['done'] ? now() : null;
                $item->done_by = $data['done'] ? $actor->getKey() : null;
            }
            if (! $item->isDirty()) {
                return $item;
            }
            $item->version++;
            $item->save();
            $this->recount($task);

            return $item;
        });
    }

    public function remove(Project $project, Task $task, TaskItem $item, int $baseVersion): void
    {
        $unit = Organization::query()->findOrFail($task->organization_id);
        $this->place->transaction($unit, function () use ($project, $task, $item, $baseVersion) {
            $this->openProject($project);
            $task = $this->lockedTask($task);
            $this->lockedItem($item, $baseVersion)->delete();
            $this->recount($task);
        });
    }

    /**
     * The order of the task's items (the ids given first, in that order).
     *
     * @param  list<string>  $ids
     */
    public function reorder(Project $project, Task $task, array $ids): void
    {
        $unit = Organization::query()->findOrFail($task->organization_id);
        $this->place->transaction($unit, function () use ($project, $task, $ids) {
            $this->openProject($project);
            $this->lockedTask($task);
            $items = $this->query($task->organization_id)->where('task_id', $task->getKey())->lockForUpdate()->get()->keyBy('id');
            $order = array_values(array_unique([...array_filter($ids, fn ($id) => $items->has($id)), ...$items->sortBy('sort_order')->keys()->all()]));
            foreach ($order as $index => $id) {
                if ($items[$id]->sort_order !== $index + 1) {
                    $items[$id]->forceFill(['sort_order' => $index + 1])->save();
                }
            }
        });
    }

    /** Refuses "done" for a task with open items when the rule asks for it (called by Tasks::move). */
    public function checkDone(Task $task): void
    {
        $open = $task->items_total - $task->items_done;
        if ($open <= 0) {
            return;
        }
        $unit = Organization::query()->findOrFail($task->organization_id);
        if ($this->rules->get('projects.done_needs_checklist', $this->contexts->forOrganization($unit)) === true) {
            throw ProjectsException::checklistOpen($open);
        }
    }

    private function recount(Task $task): void
    {
        $items = $this->query($task->organization_id)->where('task_id', $task->getKey());
        $task->forceFill([
            'items_total' => (clone $items)->count(),
            'items_done' => (clone $items)->whereNotNull('done_at')->count(),
        ])->save();
    }

    private function openProject(Project $project): void
    {
        $fresh = $this->place->query(Project::class, Organization::query()->findOrFail($project->organization_id), [$project->organization_id])
            ->whereKey($project->getKey())->firstOrFail();
        if (! $fresh->isOpen()) {
            throw ProjectsException::projectClosed();
        }
    }

    /** The task, locked: one change to its checklist at a time keeps the counts right. */
    private function lockedTask(Task $task): Task
    {
        /** @var Task */
        return Task::inTenantOf($task->organization_id)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $task->organization_id)->whereKey($task->getKey())->lockForUpdate()->firstOrFail();
    }

    private function lockedItem(TaskItem $item, int $baseVersion): TaskItem
    {
        /** @var TaskItem $fresh */
        $fresh = $this->query($item->organization_id)->whereKey($item->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $baseVersion) {
            throw ProjectsException::versionConflict();
        }

        return $fresh;
    }

    /**
     * @return Builder<TaskItem>
     */
    private function query(string $organizationId): Builder
    {
        return TaskItem::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $organizationId);
    }
}
