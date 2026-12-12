<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;

/**
 * New days for a task on the chart (PJ-8), and what that does to the tasks
 * linked after it: a later task that would start on or before this one's
 * last day is pushed to the day after, keeping its length (and so on down
 * the links). Tasks already done never move, nor do tasks without days.
 * Tasks are only pushed later, never pulled earlier. Plain days for now
 * (working days come with a Calendar service, later).
 *
 * The moves are shown first ("preview") and done only when asked: never
 * silently.
 */
class Scheduling
{
    public function __construct(
        private Workplace $place,
        private TaskLinks $links,
        private AuditLogger $audit,
    ) {}

    /**
     * What would move if the task got these days.
     *
     * @return list<array{task: Task, starts_on: ?CarbonImmutable, due_on: ?CarbonImmutable, days: int}>
     */
    public function preview(Project $project, Task $task, ?string $startsOn, ?string $dueOn): array
    {
        $this->checkSpan($startsOn, $dueOn);

        return $this->following($project, $task, $this->day($startsOn), $this->day($dueOn));
    }

    /**
     * Give the task its new days (the version seen), and move the tasks
     * after it too when asked.
     *
     * @return array{task: Task, moved: list<Task>}
     */
    public function apply(Project $project, Task $task, int $baseVersion, ?string $startsOn, ?string $dueOn, bool $moveFollowing, User $actor): array
    {
        $this->checkSpan($startsOn, $dueOn);
        $unit = Organization::query()->findOrFail($project->organization_id);

        return $this->place->transaction($unit, function () use ($unit, $project, $task, $baseVersion, $startsOn, $dueOn, $moveFollowing, $actor) {
            $fresh = $this->place->query(Project::class, $unit, [$unit->getKey()])->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            if (! $fresh->isOpen()) {
                throw ProjectsException::projectClosed();
            }
            /** @var Task $main */
            $main = $this->query($unit->getKey())->whereKey($task->getKey())->lockForUpdate()->firstOrFail();
            if ($main->version !== $baseVersion) {
                throw ProjectsException::versionConflict();
            }
            $moves = $moveFollowing ? $this->following($fresh, $main, $this->day($startsOn), $this->day($dueOn)) : [];
            $old = $this->span($main);
            $this->give($main, $this->day($startsOn), $this->day($dueOn));

            $moved = [];
            foreach ($moves as $move) {
                /** @var Task $later */
                $later = $this->query($unit->getKey())->whereKey($move['task']->getKey())->lockForUpdate()->firstOrFail();
                $this->give($later, $move['starts_on'], $move['due_on']);
                $moved[] = $later;
            }
            $this->audit->record('projects.task_scheduled', $main, old: $old, new: [
                ...$this->span($main),
                'moved' => array_map(fn (Task $later) => ['id' => $later->getKey(), ...$this->span($later)], $moved),
            ], actor: $actor, organizationId: $unit->getKey());

            return ['task' => $main, 'moved' => $moved];
        });
    }

    /**
     * The tasks after this one that its new days push later, with their new days.
     *
     * @return list<array{task: Task, starts_on: ?CarbonImmutable, due_on: ?CarbonImmutable, days: int}>
     */
    private function following(Project $project, Task $main, ?CarbonImmutable $startsOn, ?CarbonImmutable $dueOn): array
    {
        $tasks = $this->query($project->organization_id)->where('project_id', $project->getKey())->get()->keyBy('id');
        $next = $this->links->of($project)->groupBy('from_task_id')->map(fn (Collection $group) => $group->pluck('to_task_id')->all());

        /** @var array<string, array{0: ?CarbonImmutable, 1: ?CarbonImmutable}> $days */
        $days = [];
        foreach ($tasks as $id => $one) {
            $days[$id] = [$one->starts_on, $one->due_on];
        }
        $days[$main->getKey()] = [$startsOn, $dueOn];
        $shift = [];
        $queue = [$main->getKey()];
        while ($queue !== []) {
            $at = array_shift($queue);
            $end = $days[$at][1] ?? $days[$at][0];
            if ($end === null) {
                continue;
            }
            foreach ($next->get($at, []) as $afterId) {
                $after = $tasks->get($afterId);
                if ($after === null || $afterId === $main->getKey() || $after->status === Task::DONE) {
                    continue;
                }
                $begin = $days[$afterId][0] ?? $days[$afterId][1];
                if ($begin === null || $begin->gt($end)) {
                    continue;
                }
                $by = (int) $begin->diffInDays($end) + 1;
                $days[$afterId] = [$days[$afterId][0]?->addDays($by), $days[$afterId][1]?->addDays($by)];
                $shift[$afterId] = ($shift[$afterId] ?? 0) + $by;
                $queue[] = $afterId;
            }
        }

        $moves = [];
        foreach ($shift as $id => $by) {
            $moves[] = ['task' => $tasks[$id], 'starts_on' => $days[$id][0], 'due_on' => $days[$id][1], 'days' => $by];
        }
        usort($moves, fn (array $a, array $b) => strcmp(($a['starts_on'] ?? $a['due_on'])->toDateString(), ($b['starts_on'] ?? $b['due_on'])->toDateString()));

        return $moves;
    }

    private function give(Task $task, ?CarbonImmutable $startsOn, ?CarbonImmutable $dueOn): void
    {
        $task->starts_on = $startsOn;
        $task->due_on = $dueOn;
        if (! $task->isDirty()) {
            return;
        }
        if ($task->isDirty('due_on')) {
            // A new due day: the overdue notice may come again for it.
            $task->overdue_told_for = null;
        }
        $task->version++;
        $task->save();
    }

    private function checkSpan(?string $startsOn, ?string $dueOn): void
    {
        if ($startsOn === null && $dueOn === null) {
            throw ProjectsException::noDates();
        }
        Tasks::assertSpan(new Task(['starts_on' => $startsOn, 'due_on' => $dueOn]));
    }

    private function day(?string $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value)->startOfDay();
    }

    /**
     * @return array{starts_on: ?string, due_on: ?string}
     */
    private function span(Task $task): array
    {
        return ['starts_on' => $task->starts_on?->toDateString(), 'due_on' => $task->due_on?->toDateString()];
    }

    /**
     * @return Builder<Task>
     */
    private function query(string $organizationId): Builder
    {
        return Task::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $organizationId);
    }
}
