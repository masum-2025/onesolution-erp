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
use Illuminate\Support\Facades\Gate;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Http\Controllers\Concerns\FindsWorkplace;
use Modules\Projects\Http\ProjectsPresenter;
use Modules\Projects\Http\Requests\ChecklistItemRequest;
use Modules\Projects\Http\Requests\NoteRequest;
use Modules\Projects\Http\Requests\OrderRequest;
use Modules\Projects\Http\Requests\PeopleRequest;
use Modules\Projects\Http\Requests\SaveAsTemplateRequest;
use Modules\Projects\Http\Requests\TaskRequest;
use Modules\Projects\Http\Requests\TasksFromTemplateRequest;
use Modules\Projects\Http\Requests\TaskStatusRequest;
use Modules\Projects\Http\Requests\VersionRequest;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Services\Checklists;
use Modules\Projects\Services\ProjectBook;
use Modules\Projects\Services\Tasks;
use Modules\Projects\Services\Teams;
use Modules\Projects\Services\Templates;
use Modules\Projects\Services\Workplace;

/**
 * A project's tasks. projects.manage adds, changes, orders and assigns
 * them; the people a task is for (projects.work) change its status and
 * add notes and keep its checklist (PJ-1). "My tasks": everything the
 * signed-in person is on.
 */
class TaskController extends Controller
{
    use FindsWorkplace;

    public function __construct(
        private Workplace $place,
        private ProjectBook $projects,
        private Tasks $tasks,
        private ProjectsPresenter $presenter,
        private Checklists $checklists,
        private Teams $teams,
        private Templates $templates,
    ) {}

    /** The person's own tasks at the unit and below (not done unless asked), with their projects. */
    public function mine(Request $request, string $organization): JsonResponse
    {
        $unit = $this->unitWithAny($organization, ['projects.work', 'projects.view']);
        $withDone = $request->boolean('done');
        $tasks = $this->tasks->mine($unit, $request->user(), $withDone);
        $projects = $this->place->query(Project::class, $unit, $this->place->subtreeIds($unit))->whereKey($tasks->pluck('project_id')->unique()->all())->get()->keyBy('id');
        $people = collect();
        foreach ($tasks->groupBy('organization_id') as $organizationId => $group) {
            $people = $people->union($this->tasks->assigneesOf($organizationId, $group->modelKeys()));
        }
        $todays = [];

        return response()->json(['data' => $tasks->map(function (Task $task) use ($projects, $people, $request, &$todays) {
            $project = $projects[$task->project_id];
            $today = $todays[$project->company_id] ??= $this->place->today(Organization::query()->findOrFail($project->company_id));

            return [
                ...$this->presenter->task($task, $people->get($task->getKey(), collect()), $project, $today, $request->user()),
                'project' => ['id' => $project->getKey(), 'code' => $project->code, 'name' => $project->name, 'client' => $project->client_name],
            ];
        })->values()]);
    }

    public function store(TaskRequest $request, string $organization, string $project): JsonResponse
    {
        [$found] = $this->managed($organization, $project);
        $task = $this->tasks->add($found, $request->validated(), $request->user());

        return response()->json(['data' => $this->shaped($found, $task, $request->user())], 201);
    }

    /** A template's steps as tasks of this project (PJ-4): who runs its tasks. */
    public function fromTemplate(TasksFromTemplateRequest $request, string $organization, string $project): JsonResponse
    {
        [$found] = $this->managed($organization, $project);
        $template = $this->templates->find(Organization::query()->findOrFail($found->organization_id), $request->validated('template_id'));
        $made = $this->tasks->fromTemplate($found, $template, $request->validated('steps'), $request->validated('milestone_id'), $request->validated('op_id'), $request->user());

        return response()->json(['data' => array_map(fn (Task $task) => $this->shaped($found, $task, $request->user()), $made)], 201);
    }

    /** A task kept as one more step of a template: projects.configure where the template is kept. */
    public function toTemplate(SaveAsTemplateRequest $request, string $organization, string $project, string $task): JsonResponse
    {
        $unit = $this->unitWithAny($organization, ['projects.view', 'projects.work']);
        $found = $this->projects->find($unit, $project);
        if (! $this->teams->canSee($unit, $found, $request->user())) {
            throw ProjectsException::projectNotFound();
        }
        $item = $this->tasks->find($found, $task);
        $template = $this->templates->find(Organization::query()->findOrFail($found->organization_id), $request->validated('template_id'));
        $owner = $this->writable($template->organization_id, 'projects.configure');
        $saved = $this->templates->addStep($owner, $template, (int) $request->validated('base_version'), $found, $item, $request->user());

        return response()->json(['data' => $this->presenter->template($saved, $owner, $this->templates->steps($saved))]);
    }

    public function update(TaskRequest $request, string $organization, string $project, string $task): JsonResponse
    {
        [$found] = $this->managed($organization, $project);
        $changed = $this->tasks->update($found, $this->tasks->find($found, $task), (int) $request->validated('base_version'), $request->validated(), $request->user());

        return response()->json(['data' => $this->shaped($found, $changed, $request->user())]);
    }

    public function status(TaskStatusRequest $request, string $organization, string $project, string $task): JsonResponse
    {
        [$found, $item] = $this->workedOn($organization, $project, $task, $request->user());
        $moved = $this->tasks->move($found, $item, $request->validated('status'), (int) $request->validated('base_version'), $request->user());

        return response()->json(['data' => $this->shaped($found, $moved, $request->user())]);
    }

    public function people(PeopleRequest $request, string $organization, string $project, string $task): JsonResponse
    {
        [$found] = $this->managed($organization, $project);
        $assigned = $this->tasks->assign($found, $this->tasks->find($found, $task), (int) $request->validated('base_version'),
            $request->validated('user_ids'), $request->validated('lead_id'), $request->user());

        return response()->json(['data' => $this->shaped($found, $assigned, $request->user())]);
    }

    public function order(OrderRequest $request, string $organization, string $project): JsonResponse
    {
        [$found] = $this->managed($organization, $project);
        $this->tasks->reorder($found, $request->validated('ids'), $request->user());

        return response()->json(['data' => $this->tasks->of($found)->pluck('id')->values()]);
    }

    public function notes(string $organization, string $project, string $task): JsonResponse
    {
        $unit = $this->unitWithAny($organization, ['projects.view', 'projects.work']);
        $found = $this->projects->find($unit, $project);
        $item = $this->tasks->find($found, $task);
        // Without projects.view: the project's team, or the notes of one's own tasks.
        if (! $this->teams->canSee($unit, $found, request()->user()) && ! $this->tasks->isOn($item, request()->user())) {
            throw ProjectsException::notYourTask();
        }

        return response()->json(['data' => $this->tasks->notes($item)->map(fn ($note) => $this->presenter->note($note))->values()]);
    }

    public function addNote(NoteRequest $request, string $organization, string $project, string $task): JsonResponse
    {
        [$found, $item] = $this->workedOn($organization, $project, $task, $request->user());
        $note = $this->tasks->note($found, $item, $request->validated('body'), $request->user());

        return response()->json(['data' => $this->presenter->note($note)], 201);
    }

    /** The task's checklist: read like its notes. */
    public function items(string $organization, string $project, string $task): JsonResponse
    {
        $unit = $this->unitWithAny($organization, ['projects.view', 'projects.work']);
        $found = $this->projects->find($unit, $project);
        $item = $this->tasks->find($found, $task);
        if (! $this->teams->canSee($unit, $found, request()->user()) && ! $this->tasks->isOn($item, request()->user())) {
            throw ProjectsException::notYourTask();
        }

        return response()->json(['data' => $this->checklists->of($item)->map(fn ($row) => $this->presenter->item($row))->values()]);
    }

    public function addItem(ChecklistItemRequest $request, string $organization, string $project, string $task): JsonResponse
    {
        [$found, $item] = $this->workedOn($organization, $project, $task, $request->user());
        $made = $this->checklists->add($found, $item, $request->validated('title'), $request->validated('op_id'), $request->user());

        return response()->json(['data' => $this->presenter->item($made), 'task' => $this->shaped($found, $this->tasks->find($found, $task), $request->user())], 201);
    }

    public function changeItem(ChecklistItemRequest $request, string $organization, string $project, string $task, string $entry): JsonResponse
    {
        [$found, $item] = $this->workedOn($organization, $project, $task, $request->user());
        $data = array_intersect_key($request->validated(), array_flip(['title', 'done']));
        if (array_key_exists('done', $data)) {
            $data['done'] = (bool) $data['done'];
        }
        $changed = $this->checklists->change($found, $item, $this->checklists->find($item, $entry), (int) $request->validated('base_version'), $data, $request->user());

        return response()->json(['data' => $this->presenter->item($changed), 'task' => $this->shaped($found, $this->tasks->find($found, $task), $request->user())]);
    }

    public function removeItem(VersionRequest $request, string $organization, string $project, string $task, string $entry): JsonResponse
    {
        [$found, $item] = $this->workedOn($organization, $project, $task, $request->user());
        $this->checklists->remove($found, $item, $this->checklists->find($item, $entry), (int) $request->validated('base_version'));

        return response()->json(['data' => null, 'task' => $this->shaped($found, $this->tasks->find($found, $task), $request->user())]);
    }

    public function orderItems(OrderRequest $request, string $organization, string $project, string $task): JsonResponse
    {
        [$found, $item] = $this->workedOn($organization, $project, $task, $request->user());
        $this->checklists->reorder($found, $item, $request->validated('ids'));

        return response()->json(['data' => $this->checklists->of($item)->pluck('id')->values()]);
    }

    /**
     * A project the person manages, written from here.
     *
     * @return array{0: Project}
     */
    private function managed(string $organization, string $project): array
    {
        $unit = $this->unitWithAny($organization, ['projects.view', 'projects.work']);
        $found = $this->projects->find($unit, $project);
        if (! $this->teams->canSee($unit, $found, request()->user())) {
            throw ProjectsException::projectNotFound();
        }
        if (! app(CurrentContext::class)->canWriteTo($found->organization_id)) {
            throw OrganizationAccessDenied::writeOutsideScope();
        }
        // PJ-2: projects.manage there, or the project's team manager.
        if (! $this->teams->canManage($found, request()->user())) {
            throw new AuthorizationException(__('tenancy.errors.forbidden'));
        }

        return [$found];
    }

    /**
     * A task the person manages, or is on with projects.work.
     *
     * @return array{0: Project, 1: Task}
     */
    private function workedOn(string $organization, string $project, string $task, User $user): array
    {
        $unit = $this->unitWithAny($organization, ['projects.manage', 'projects.work']);
        $found = $this->projects->find($unit, $project);
        $item = $this->tasks->find($found, $task);
        $at = Organization::query()->findOrFail($found->organization_id);
        if (! app(CurrentContext::class)->canWriteTo($at->getKey())) {
            throw OrganizationAccessDenied::writeOutsideScope();
        }
        $manages = $this->teams->canManage($found, $user);
        if (! $manages && ! (Gate::allows('projects.work', $at) && $this->tasks->isOn($item, $user))) {
            throw ProjectsException::notYourTask();
        }

        return [$found, $item];
    }

    /**
     * @return array<string, mixed>
     */
    private function shaped(Project $project, Task $task, User $viewer): array
    {
        $people = $this->tasks->assigneesOf($task->organization_id, [$task->getKey()])->get($task->getKey(), collect());
        $today = $this->place->today(Organization::query()->findOrFail($project->company_id));

        return $this->presenter->task($task, $people, $this->projects->find(Organization::query()->findOrFail($project->organization_id), $project->getKey()), $today, $viewer);
    }
}
