<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Models\TaskItem;
use Modules\Projects\Models\TemplateTask;

/**
 * A template's steps made into a project's tasks (PJ-4), inside the
 * caller's transaction: the title and checklist in the company's language,
 * due the step's days after the given day, its priority, and its milestone
 * (the template's milestone made for this project, or the one given).
 */
class Planting
{
    /**
     * @param  Collection<int, TemplateTask>  $steps
     * @param  array<int, string>  $milestoneIds  template milestone number => project milestone id
     * @return list<Task>
     */
    public function plant(Project $project, Collection $steps, CarbonImmutable $from, string $locale, User $actor, array $milestoneIds = [], ?string $milestoneId = null, ?string $opId = null): array
    {
        $tasks = Task::inTenantOf($project->organization_id)->withoutGlobalScope(OrganizationScope::class);
        $sort = (int) (clone $tasks)->where('project_id', $project->getKey())->max('sort_order');
        $made = [];
        foreach ($steps->values() as $index => $step) {
            $items = array_map(fn (string $title) => mb_substr($title, 0, 200), $step->checklistIn($locale));
            $task = (clone $tasks)->create([
                'organization_id' => $project->organization_id,
                'project_id' => $project->getKey(),
                'title' => mb_substr($step->textIn('title', $locale), 0, 200),
                'status' => Task::TODO,
                'priority' => in_array($step->priority, Task::PRIORITIES, true) ? $step->priority : 'normal',
                'due_on' => $from->addDays($step->due_after_days)->toDateString(),
                'milestone_id' => $milestoneId ?? ($step->milestone_no === null ? null : ($milestoneIds[$step->milestone_no] ?? null)),
                'sort_order' => $sort + $index + 1,
                // Sent twice (offline): the same tasks, found by their op_id.
                'op_id' => $opId === null ? null : mb_substr("{$opId}:{$index}", 0, 64),
                'items_total' => count($items),
                'items_done' => 0,
                'created_by' => $actor->getKey(),
                'version' => 1,
            ]);
            foreach ($items as $position => $title) {
                TaskItem::inTenantOf($project->organization_id)->withoutGlobalScope(OrganizationScope::class)->create([
                    'organization_id' => $project->organization_id,
                    'task_id' => $task->getKey(),
                    'title' => $title,
                    'sort_order' => $position + 1,
                    'created_by' => $actor->getKey(),
                    'version' => 1,
                ]);
            }
            $made[] = $task;
        }

        return $made;
    }
}
