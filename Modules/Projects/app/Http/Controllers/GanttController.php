<?php

namespace Modules\Projects\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Exceptions\OrganizationAccessDenied;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Http\Controllers\Concerns\FindsWorkplace;
use Modules\Projects\Http\ProjectsPresenter;
use Modules\Projects\Http\Requests\ScheduleRequest;
use Modules\Projects\Http\Requests\TaskLinkRequest;
use Modules\Projects\Models\Milestone;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Models\TaskLink;
use Modules\Projects\Services\Milestones;
use Modules\Projects\Services\ProjectBook;
use Modules\Projects\Services\Scheduling;
use Modules\Projects\Services\TaskLinks;
use Modules\Projects\Services\Tasks;
use Modules\Projects\Services\Teams;
use Modules\Projects\Services\Timesheets;
use Modules\Projects\Services\Workplace;

/**
 * The project's Gantt chart (PJ-8): its tasks with their days, the links
 * between them and its milestones, for everyone who sees the project (kept
 * offline as one answer). Who runs the project's tasks (projects.manage,
 * or its team manager) links tasks and moves them on the chart; a move
 * first says which later tasks it pushes, and moves them only when asked.
 */
class GanttController extends Controller
{
    use FindsWorkplace;

    public function __construct(
        private Workplace $place,
        private ProjectBook $projects,
        private Tasks $tasks,
        private TaskLinks $links,
        private Scheduling $scheduling,
        private Milestones $milestones,
        private Teams $teams,
        private Timesheets $timesheets,
        private ProjectsPresenter $presenter,
    ) {}

    public function show(Request $request, string $organization, string $project): JsonResponse
    {
        $found = $this->seen($organization, $project, $request->user());
        $company = Organization::query()->findOrFail($found->company_id);
        $today = $this->place->today($company);
        $tasks = $this->tasks->of($found);
        $people = $this->tasks->assigneesOf($found->organization_id, $tasks->modelKeys());
        $unit = Organization::query()->findOrFail($found->organization_id);

        return response()->json(['data' => [
            'project' => [
                'id' => $found->getKey(),
                'starts_on' => $found->starts_on?->toDateString(),
                'due_on' => $found->due_on?->toDateString(),
                'status' => $found->status,
            ],
            'today' => $today->toDateString(),
            // 0 = Sunday … 6 = Saturday (rule regional.week_start).
            'week_starts' => $this->timesheets->weekStart($unit, $today)->dayOfWeek,
            'tasks' => $tasks->map(fn (Task $task) => $this->presenter->task($task, $people->get($task->getKey(), collect()), $found, $today, $request->user()))->values(),
            'links' => $this->links->of($found)->map(fn (TaskLink $link) => $this->shapedLink($link, $tasks->keyBy('id')))->values(),
            'milestones' => $this->milestones->of($found)->map(fn (Milestone $milestone) => [
                'id' => $milestone->getKey(),
                'title' => $milestone->title,
                'due_on' => $milestone->due_on?->toDateString(),
                'status' => $milestone->status,
            ])->values(),
        ], 'meta' => ['can' => ['plan' => $this->canPlan($found, $request->user())]]]);
    }

    /**
     * @param  Collection<string, Task>  $tasks
     * @return array<string, mixed>
     */
    private function shapedLink(TaskLink $link, Collection $tasks): array
    {
        $from = $tasks->get($link->from_task_id);
        $to = $tasks->get($link->to_task_id);
        $end = $from?->due_on ?? $from?->starts_on;
        $begin = $to?->starts_on ?? $to?->due_on;

        return [
            'id' => $link->getKey(),
            'from_task_id' => $link->from_task_id,
            'to_task_id' => $link->to_task_id,
            'type' => $link->type,
            // The later task starts on or before the earlier one's last day.
            'clash' => $end !== null && $begin !== null && ! $begin->gt($end),
        ];
    }

    public function storeLink(TaskLinkRequest $request, string $organization, string $project): JsonResponse
    {
        $found = $this->managed($organization, $project, $request->user());
        $link = $this->links->add($found, $request->validated('from_task_id'), $request->validated('to_task_id'), $request->user());

        return response()->json(['data' => $this->shapedLink($link, $this->tasks->of($found)->keyBy('id'))], 201);
    }

    public function destroyLink(Request $request, string $organization, string $project, string $link): JsonResponse
    {
        $found = $this->managed($organization, $project, $request->user());
        $this->links->remove($found, $this->links->find($found, $link), $request->user());

        return response()->json(null, 204);
    }

    /** New days for a task: "preview" lists what would move; otherwise it is done. */
    public function schedule(ScheduleRequest $request, string $organization, string $project, string $task): JsonResponse
    {
        $found = $this->managed($organization, $project, $request->user());
        $item = $this->tasks->find($found, $task);
        $startsOn = $request->validated('starts_on');
        $dueOn = $request->validated('due_on');

        if ($request->boolean('preview')) {
            $moves = $this->scheduling->preview($found, $item, $startsOn, $dueOn);

            return response()->json(['data' => ['moves' => array_map(fn (array $move) => [
                'id' => $move['task']->getKey(),
                'title' => $move['task']->title,
                'starts_on' => $move['task']->starts_on?->toDateString(),
                'due_on' => $move['task']->due_on?->toDateString(),
                'new_starts_on' => $move['starts_on']?->toDateString(),
                'new_due_on' => $move['due_on']?->toDateString(),
                'days' => $move['days'],
            ], $moves)]]);
        }

        $done = $this->scheduling->apply($found, $item, (int) $request->validated('base_version'), $startsOn, $dueOn, $request->boolean('move_following'), $request->user());
        $today = $this->place->today(Organization::query()->findOrFail($found->company_id));
        $ids = [$done['task']->getKey(), ...array_map(fn (Task $later) => $later->getKey(), $done['moved'])];
        $people = $this->tasks->assigneesOf($found->organization_id, $ids);
        $shape = fn (Task $one) => $this->presenter->task($one, $people->get($one->getKey(), collect()), $found, $today, $request->user());

        return response()->json(['data' => $shape($done['task']), 'moved' => array_map($shape, $done['moved'])]);
    }

    private function canPlan(Project $project, User $user): bool
    {
        return $project->isOpen() && app(CurrentContext::class)->canWriteTo($project->organization_id) && $this->teams->canManage($project, $user);
    }

    /** A project the person sees (projects.view, or on its team). */
    private function seen(string $organization, string $project, User $user): Project
    {
        $unit = $this->unitWithAny($organization, ['projects.view', 'projects.work']);
        $found = $this->projects->find($unit, $project);
        if (! $this->teams->canSee($unit, $found, $user)) {
            throw ProjectsException::projectNotFound();
        }

        return $found;
    }

    /** Who runs the project's tasks, writing at its unit. */
    private function managed(string $organization, string $project, User $user): Project
    {
        $found = $this->seen($organization, $project, $user);
        if (! app(CurrentContext::class)->canWriteTo($found->organization_id)) {
            throw OrganizationAccessDenied::writeOutsideScope();
        }
        if (! $this->teams->canManage($found, $user)) {
            throw new AuthorizationException(__('tenancy.errors.forbidden'));
        }

        return $found;
    }
}
