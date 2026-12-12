<?php

namespace Modules\Projects\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Exceptions\OrganizationAccessDenied;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Http\Controllers\Concerns\FindsWorkplace;
use Modules\Projects\Http\Requests\RateRequest;
use Modules\Projects\Http\Requests\TimeBillRequest;
use Modules\Projects\Http\Requests\TimeDecisionRequest;
use Modules\Projects\Http\Requests\TimeEntryRequest;
use Modules\Projects\Http\Requests\TimeUnlockRequest;
use Modules\Projects\Http\Requests\VersionRequest;
use Modules\Projects\Http\Requests\WeekRequest;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Models\TimeEntry;
use Modules\Projects\Services\ProjectBook;
use Modules\Projects\Services\Teams;
use Modules\Projects\Services\Timesheets;
use Modules\Projects\Services\Workplace;

/**
 * Timesheets (PJ-6). A project's managers and members write their own time;
 * who runs the project's tasks sees everyone's, approves, returns and
 * unlocks it; projects.bill sees the money and sets the hourly rate; billing
 * also needs accounting.sell (like milestones). Others on the project see
 * only their own time, never money.
 */
class TimesheetController extends Controller
{
    use FindsWorkplace;

    /** @var array<string, string> */
    private array $names = [];

    /** @var array<string, string> */
    private array $tasks = [];

    public function __construct(
        private Workplace $place,
        private ProjectBook $projects,
        private Teams $teams,
        private Timesheets $time,
    ) {}

    /** The person's own week over all projects here, and where they may write time. */
    public function week(WeekRequest $request, string $organization): JsonResponse
    {
        $unit = $this->unitWithAny($organization, ['projects.work', 'projects.manage']);
        $user = $request->user();
        $start = $this->time->weekStart($unit, CarbonImmutable::parse($request->validated('week'), 'UTC'));
        $entries = $this->time->week($unit, $user, $start);
        $places = $this->time->placesFor($unit, $user, $entries->pluck('task_id')->filter()->unique()->values()->all());
        $projects = $places->pluck('project')->keyBy('id');
        // Projects of entries the person can no longer write on (closed, left the team) are still named.
        $missing = $entries->pluck('project_id')->unique()->diff($projects->keys())->values()->all();
        if ($missing !== []) {
            $projects = $projects->union($this->place->query(Project::class, $unit, $this->place->subtreeIds($unit))->whereKey($missing)->get()->keyBy('id'));
        }
        $this->remember($entries);
        $today = $this->place->today($this->place->companyOf($unit));

        return response()->json([
            'data' => $entries->map(fn (TimeEntry $entry) => $this->shaped($projects[$entry->project_id], $entry, $user, $today))->values(),
            'meta' => [
                'week' => ['start' => $start->toDateString(), 'end' => $start->addDays(6)->toDateString()],
                'today' => $today->toDateString(),
                ...$this->time->limits($unit),
                'projects' => $places->map(fn (array $place) => [
                    'id' => $place['project']->getKey(),
                    'code' => $place['project']->code,
                    'name' => $place['project']->name,
                    'tasks' => $place['tasks']->map(fn (Task $task) => ['id' => $task->getKey(), 'title' => $task->title])->all(),
                ])->values(),
                'named' => $projects->map(fn (Project $project) => ['id' => $project->getKey(), 'code' => $project->code, 'name' => $project->name])->values(),
            ],
        ]);
    }

    /** Sends the person's week for approval. */
    public function submit(WeekRequest $request, string $organization): JsonResponse
    {
        $unit = $this->unitWithAny($organization, ['projects.work', 'projects.manage']);
        $start = $this->time->weekStart($unit, CarbonImmutable::parse($request->validated('week'), 'UTC'));

        return response()->json(['data' => ['sent' => $this->time->submitWeek($unit, $request->user(), $start)]]);
    }

    /** Submitted time the person may approve, here and below. */
    public function waiting(Request $request, string $organization): JsonResponse
    {
        $unit = $this->unitWithAny($organization, ['projects.work', 'projects.manage']);
        $entries = $this->time->waiting($unit, $request->user());
        $projects = $this->place->query(Project::class, $unit, $this->place->subtreeIds($unit))->whereKey($entries->pluck('project_id')->unique()->all())->get()->keyBy('id');
        $this->remember($entries);
        $today = $this->place->today($this->place->companyOf($unit));

        return response()->json(['data' => $entries->groupBy('project_id')->map(fn (Collection $group, string $projectId) => [
            'project' => ['id' => $projectId, 'code' => $projects[$projectId]->code, 'name' => $projects[$projectId]->name],
            'entries' => $group->map(fn (TimeEntry $entry) => $this->shaped($projects[$projectId], $entry, $request->user(), $today))->values(),
        ])->values()]);
    }

    /** The project's time (others' only for who sees all), with a summary per person. */
    public function index(Request $request, string $organization, string $project): JsonResponse
    {
        $found = $this->seen($organization, $project, $request->user());
        $range = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $user = $request->user();
        $entries = $this->time->of($found, $user, $range['from'] ?? null, $range['to'] ?? null);
        $this->remember($entries);
        $today = $this->place->today(Organization::query()->findOrFail($found->company_id));
        $money = $this->time->seesMoney($found, $user);

        return response()->json([
            'data' => $entries->map(fn (TimeEntry $entry) => $this->shaped($found, $entry, $user, $today))->values(),
            'meta' => [
                'summary' => collect($this->time->summary($entries))->map(fn (array $row) => [...$row, 'name' => $this->names[$row['user_id']] ?? null])->all(),
                'rate' => $money ? ['hourly_rate_minor' => $found->hourly_rate_minor, 'currency_code' => $this->place->currency(Organization::query()->findOrFail($found->company_id))] : null,
                'today' => $today->toDateString(),
                ...$this->time->limits(Organization::query()->findOrFail($found->organization_id)),
                'can' => [
                    'log' => $this->time->canLog($found, $user),
                    'approve' => $this->time->canApprove($found, $user),
                    'rate' => $money && $found->status !== Project::CANCELLED && app(CurrentContext::class)->canWriteTo($found->organization_id),
                    'bill' => $this->time->billable($found, $user) && (int) $found->hourly_rate_minor > 0,
                ],
            ],
        ]);
    }

    public function store(TimeEntryRequest $request, string $organization, string $project): JsonResponse
    {
        $found = $this->seen($organization, $project, $request->user());
        $entry = $this->time->log($found, $request->validated(), $request->user());

        return response()->json(['data' => $this->one($found, $entry, $request->user())], 201);
    }

    public function update(TimeEntryRequest $request, string $organization, string $project, string $entry): JsonResponse
    {
        $found = $this->seen($organization, $project, $request->user());
        $data = $request->validated();
        $changed = $this->time->change($found, $this->time->find($found, $entry), (int) $data['base_version'], $data, $request->user());

        return response()->json(['data' => $this->one($found, $changed, $request->user())]);
    }

    public function destroy(VersionRequest $request, string $organization, string $project, string $entry): JsonResponse
    {
        $found = $this->seen($organization, $project, $request->user());
        $this->time->remove($found, $this->time->find($found, $entry), (int) $request->validated('base_version'), $request->user());

        return response()->json(null, 204);
    }

    public function approve(TimeDecisionRequest $request, string $organization, string $project): JsonResponse
    {
        $found = $this->approver($organization, $project, $request->user());
        $done = $this->time->approve($found, $request->validated('entry_ids'), $request->user());

        return response()->json(['data' => $this->many($found, $done, $request->user())]);
    }

    public function giveBack(TimeDecisionRequest $request, string $organization, string $project): JsonResponse
    {
        $found = $this->approver($organization, $project, $request->user());
        $done = $this->time->giveBack($found, $request->validated('entry_ids'), $request->validated('note'), $request->user());

        return response()->json(['data' => $this->many($found, $done, $request->user())]);
    }

    public function unlock(TimeUnlockRequest $request, string $organization, string $project, string $entry): JsonResponse
    {
        $found = $this->approver($organization, $project, $request->user());
        $opened = $this->time->unlock($found, $this->time->find($found, $entry), (int) $request->validated('base_version'), $request->validated('reason'), $request->user());

        return response()->json(['data' => $this->one($found, $opened, $request->user())]);
    }

    /** The project's hourly rate: projects.bill at its unit. */
    public function rate(RateRequest $request, string $organization, string $project): JsonResponse
    {
        $found = $this->seen($organization, $project, $request->user());
        $this->writable($found->organization_id, 'projects.bill');
        $rate = $request->validated('hourly_rate_minor');
        $changed = $this->time->setRate($found, (int) $request->validated('base_version'), $rate === null ? null : (int) $rate, $request->user());

        return response()->json(['data' => [
            'hourly_rate_minor' => $changed->hourly_rate_minor,
            'currency_code' => $this->place->currency(Organization::query()->findOrFail($changed->company_id)),
            'version' => $changed->version,
        ]]);
    }

    /** A draft invoice in Accounting for approved billable time (Accounting checks its own rules again). */
    public function bill(TimeBillRequest $request, string $organization, string $project): JsonResponse
    {
        $found = $this->seen($organization, $project, $request->user());
        $this->writable($found->organization_id, 'projects.bill');
        Gate::authorize('accounting.sell', Organization::query()->findOrFail($found->company_id));
        $done = $this->time->bill($found, $request->validated('entry_ids'), $request->validated('issue_date'), $request->validated('tax_code_id'), $request->user());

        return response()->json(['data' => ['invoice' => $done['invoice'], 'entries' => $this->many($found, $done['entries'], $request->user())]], 201);
    }

    /**
     * @param  Collection<int, TimeEntry>  $entries
     * @return list<array<string, mixed>>
     */
    private function many(Project $project, Collection $entries, User $user): array
    {
        $this->remember($entries);
        $today = $this->place->today(Organization::query()->findOrFail($project->company_id));

        return $entries->map(fn (TimeEntry $entry) => $this->shaped($project, $entry, $user, $today))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function one(Project $project, TimeEntry $entry, User $user): array
    {
        return $this->many($project, collect([$entry]), $user)[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function shaped(Project $project, TimeEntry $entry, User $user, CarbonImmutable $today): array
    {
        $money = $this->time->seesMoney($project, $user);
        $approves = $this->time->canApprove($project, $user);

        return [
            'id' => $entry->getKey(),
            'project_id' => $entry->project_id,
            'task' => $entry->task_id === null ? null : ['id' => $entry->task_id, 'title' => $this->tasks[$entry->task_id] ?? null],
            'user' => ['id' => $entry->user_id, 'name' => $this->names[$entry->user_id] ?? null],
            'worked_on' => $entry->worked_on->toDateString(),
            'minutes' => $entry->minutes,
            'note' => $entry->note,
            'billable' => $entry->billable,
            'status' => $entry->status,
            'return_note' => $entry->return_note,
            'decided_by' => $entry->decided_by === null ? null : ['id' => $entry->decided_by, 'name' => $this->names[$entry->decided_by] ?? null],
            'decided_at' => $entry->decided_at?->toIso8601String(),
            'billed' => $entry->isBilled(),
            'invoice_id' => $money ? $entry->invoice_id : null,
            'version' => $entry->version,
            'can' => [
                'edit' => $this->time->changeable($project, $entry, $user, $today),
                'approve' => $approves && $entry->status === TimeEntry::SUBMITTED,
                'unlock' => $approves && $entry->status === TimeEntry::APPROVED && ! $entry->isBilled(),
            ],
        ];
    }

    /**
     * Names of the people and titles of the tasks in a list.
     *
     * @param  Collection<int, TimeEntry>  $entries
     */
    private function remember(Collection $entries): void
    {
        $people = array_values(array_diff(array_unique(array_filter([...$entries->pluck('user_id')->all(), ...$entries->pluck('decided_by')->all()])), array_keys($this->names)));
        if ($people !== []) {
            $this->names += User::query()->whereKey($people)->pluck('name', 'id')->all();
        }
        foreach ($entries->whereNotNull('task_id')->groupBy('organization_id') as $organizationId => $group) {
            $this->tasks += Task::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $organizationId)
                ->whereKey($group->pluck('task_id')->unique()->all())->pluck('title', 'id')->all();
        }
    }

    /** A project the person sees (projects.view, or on its team). */
    private function seen(string $organization, string $project, User $user): Project
    {
        $unit = $this->unitWithAny($organization, ['projects.view', 'projects.work', 'projects.manage']);
        $found = $this->projects->find($unit, $project);
        if (! $this->teams->canSee($unit, $found, $user)) {
            throw ProjectsException::projectNotFound();
        }

        return $found;
    }

    /** Who approves the project's time, writing at its unit. */
    private function approver(string $organization, string $project, User $user): Project
    {
        $found = $this->seen($organization, $project, $user);
        if (! app(CurrentContext::class)->canWriteTo($found->organization_id)) {
            throw OrganizationAccessDenied::writeOutsideScope();
        }
        if (! $this->time->canApprove($found, $user)) {
            throw new AuthorizationException(__('tenancy.errors.forbidden'));
        }

        return $found;
    }
}
