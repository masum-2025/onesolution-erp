<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\Member;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;
use Modules\Projects\Models\TaskAssignee;
use Modules\Projects\Models\TimeEntry;

/**
 * Timesheets (PJ-6). The project's managers and members write the time they
 * worked on it, a day at a time, as far back as the rule
 * projects.timesheet_edit_days and up to projects.timesheet_max_day_minutes a
 * day over all projects. A person sends their week; who runs the project
 * approves it (then it is locked) or returns it with a note. A manager can
 * unlock an approved entry with a reason. Billable approved time is billed
 * at the project's hourly rate as a draft invoice in Accounting (the same
 * path as milestones); a billed entry never changes. Approval, unlocking,
 * rate changes and billing are audited.
 */
class Timesheets
{
    private const DAYS = ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6];

    public function __construct(
        private Workplace $place,
        private Teams $teams,
        private Milestones $milestones,
        private Billing $billing,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /** The first day of the week holding this day (rule regional.week_start). */
    public function weekStart(Organization $unit, CarbonImmutable $day): CarbonImmutable
    {
        $first = self::DAYS[(string) $this->rules->get('regional.week_start', $this->contexts->forOrganization($unit))] ?? 1;

        return $day->subDays(($day->dayOfWeek - $first + 7) % 7)->startOfDay();
    }

    /**
     * @return array{edit_days: int, max_day_minutes: int}
     */
    public function limits(Organization $unit): array
    {
        $context = $this->contexts->forOrganization($unit);

        return [
            'edit_days' => (int) $this->rules->get('projects.timesheet_edit_days', $context),
            'max_day_minutes' => (int) $this->rules->get('projects.timesheet_max_day_minutes', $context),
        ];
    }

    /** May write their own time here: works on projects at its unit, a manager or member of its team, the project open. */
    public function canLog(Project $project, User $user): bool
    {
        $unit = Organization::query()->findOrFail($project->organization_id);

        return $project->isOpen() && app(CurrentContext::class)->canWriteTo($unit->getKey())
            && (Gate::forUser($user)->allows('projects.work', $unit) || Gate::forUser($user)->allows('projects.manage', $unit))
            && in_array($user->getKey(), $this->teams->workerIds($project), true);
    }

    /** Approves, returns and unlocks the project's time: who runs its tasks, writing at its unit. */
    public function canApprove(Project $project, User $user): bool
    {
        return $project->status !== Project::CANCELLED
            && app(CurrentContext::class)->canWriteTo($project->organization_id)
            && $this->teams->canManage($project, $user);
    }

    /** Sees everyone's time on the project (else only their own): projects.view there, or runs its tasks. */
    public function seesAll(Project $project, User $user): bool
    {
        return Gate::forUser($user)->allows('projects.view', Organization::query()->findOrFail($project->organization_id))
            || $this->teams->canManage($project, $user);
    }

    /** Bills time and sees its money: like milestones (projects.bill, accounting.sell, books, a CRM client). */
    public function billable(Project $project, User $user): bool
    {
        return $this->milestones->billable($project, $user);
    }

    /** Sees and sets the hourly rate: projects.bill at the project's unit. */
    public function seesMoney(Project $project, User $user): bool
    {
        return Gate::forUser($user)->allows('projects.bill', Organization::query()->findOrFail($project->organization_id));
    }

    /**
     * The project's time (only the person's own unless they see all), newest day first.
     *
     * @return Collection<int, TimeEntry>
     */
    public function of(Project $project, User $user, ?string $from = null, ?string $to = null): Collection
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())
            ->when(! $this->seesAll($project, $user), fn (Builder $query) => $query->where('user_id', $user->getKey()))
            ->when($from !== null, fn (Builder $query) => $query->where('worked_on', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('worked_on', '<=', $to))
            ->orderByDesc('worked_on')->orderBy('created_at')->orderBy('id')
            ->limit(1000)->get();
    }

    /**
     * The person's own time in one week, over the projects at the unit and below.
     *
     * @return Collection<int, TimeEntry>
     */
    public function week(Organization $unit, User $user, CarbonImmutable $start): Collection
    {
        return $this->place->query(TimeEntry::class, $unit, $this->place->subtreeIds($unit))
            ->where('user_id', $user->getKey())
            ->whereBetween('worked_on', [$start->toDateString(), $start->addDays(6)->toDateString()])
            ->orderBy('worked_on')->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * Open projects at the unit and below where the person may write time, with
     * the tasks they are on (not done) or already have time on.
     *
     * @param  list<string>  $taskIdsWithTime
     * @return Collection<int, array{project: Project, tasks: Collection<int, Task>}>
     */
    public function placesFor(Organization $unit, User $user, array $taskIdsWithTime = []): Collection
    {
        $units = $this->place->subtreeIds($unit);
        $projectIds = Member::inTenantOf($unit)->withoutGlobalScope(OrganizationScope::class)
            ->whereIn('organization_id', $units)->where('user_id', $user->getKey())->where('role', '!=', Member::VIEWER)
            ->pluck('project_id')->all();
        $projects = $this->place->query(Project::class, $unit, $units)->whereKey($projectIds)->whereIn('status', Project::OPEN)
            ->orderBy('code')->get()
            ->filter(fn (Project $project) => $this->canLog($project, $user));
        $tasks = $this->place->query(Task::class, $unit, $units)->whereIn('project_id', $projects->modelKeys())
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $mine) => $mine->where('status', '!=', Task::DONE)
                    ->whereIn('id', TaskAssignee::inTenantOf($unit)->withoutGlobalScope(OrganizationScope::class)
                        ->where('user_id', $user->getKey())->select('task_id')))
                ->orWhereIn('id', $taskIdsWithTime))
            ->orderBy('sort_order')->get()->groupBy('project_id');

        return $projects->values()->map(fn (Project $project) => ['project' => $project, 'tasks' => $tasks->get($project->getKey(), collect())->values()]);
    }

    /**
     * Submitted time the person may approve, at the unit and below.
     *
     * @return Collection<int, TimeEntry>
     */
    public function waiting(Organization $unit, User $user): Collection
    {
        $units = $this->place->subtreeIds($unit);
        $entries = $this->place->query(TimeEntry::class, $unit, $units)->where('status', TimeEntry::SUBMITTED)
            ->orderBy('worked_on')->orderBy('id')->limit(1000)->get();
        if ($entries->isEmpty()) {
            return $entries;
        }
        $projects = $this->place->query(Project::class, $unit, $units)->whereKey($entries->pluck('project_id')->unique()->all())->get()
            ->filter(fn (Project $project) => $this->canApprove($project, $user))->keyBy('id');

        return $entries->filter(fn (TimeEntry $entry) => $projects->has($entry->project_id))->values();
    }

    public function find(Project $project, string $id): TimeEntry
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())->whereKey($id)->first()
            ?? throw ProjectsException::timeNotFound();
    }

    /** The person may still change or remove this entry of their own. */
    public function changeable(Project $project, TimeEntry $entry, User $user, ?CarbonImmutable $today = null): bool
    {
        if ($entry->user_id !== $user->getKey() || ! $entry->isChangeable() || ! $this->canLog($project, $user)) {
            return false;
        }
        $unit = Organization::query()->findOrFail($project->organization_id);
        $today ??= $this->place->today(Organization::query()->findOrFail($project->company_id));

        return $entry->worked_on->gte($today->subDays($this->limits($unit)['edit_days']));
    }

    /**
     * @param  array{worked_on: string, minutes: int, task_id?: string|null, note?: string|null, billable?: bool, op_id?: string|null}  $data
     */
    public function log(Project $project, array $data, User $actor): TimeEntry
    {
        if (! $this->canLog($project, $actor)) {
            throw ProjectsException::cannotLogTime();
        }
        $unit = Organization::query()->findOrFail($project->organization_id);

        return $this->place->transaction($unit, function () use ($unit, $project, $data, $actor) {
            $project = $this->lockedProject($project);
            if (! empty($data['op_id'])) {
                $again = $this->query($project->organization_id)->where('project_id', $project->getKey())->where('op_id', $data['op_id'])->first();
                if ($again !== null) {
                    return $again;
                }
            }
            $this->assertTask($project, $data['task_id'] ?? null);
            $this->assertDay($unit, $project, $actor, (string) $data['worked_on'], (int) $data['minutes'], null);

            return $this->query($project->organization_id)->create([
                'organization_id' => $project->organization_id,
                'project_id' => $project->getKey(),
                'task_id' => $data['task_id'] ?? null,
                'user_id' => $actor->getKey(),
                'worked_on' => $data['worked_on'],
                'minutes' => (int) $data['minutes'],
                'note' => ($data['note'] ?? null) ?: null,
                'billable' => (bool) ($data['billable'] ?? true),
                'status' => TimeEntry::DRAFT,
                'op_id' => ($data['op_id'] ?? null) ?: null,
                'created_by' => $actor->getKey(),
                'version' => 1,
            ]);
        });
    }

    /**
     * Day, minutes, task, note, billable; the person's own, while draft or returned
     * (a returned entry becomes a draft again).
     *
     * @param  array<string, mixed>  $data
     */
    public function change(Project $project, TimeEntry $entry, int $baseVersion, array $data, User $actor): TimeEntry
    {
        $unit = Organization::query()->findOrFail($project->organization_id);

        return $this->place->transaction($unit, function () use ($unit, $project, $entry, $baseVersion, $data, $actor) {
            $entry = $this->lockedOwn($project, $entry, $baseVersion, $actor);
            if (array_key_exists('task_id', $data)) {
                $this->assertTask($project, $data['task_id']);
            }
            $day = (string) ($data['worked_on'] ?? $entry->worked_on->toDateString());
            $minutes = (int) ($data['minutes'] ?? $entry->minutes);
            $this->assertDay($unit, $project, $actor, $day, $minutes, $entry->getKey());
            $entry->forceFill([
                ...collect($data)->only(['task_id', 'worked_on', 'minutes', 'note', 'billable'])->all(),
                'status' => TimeEntry::DRAFT,
                'version' => $entry->version + 1,
            ])->save();

            return $entry;
        });
    }

    public function remove(Project $project, TimeEntry $entry, int $baseVersion, User $actor): void
    {
        $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $entry, $baseVersion, $actor) {
            $this->lockedOwn($project, $entry, $baseVersion, $actor)->delete();
        });
    }

    /**
     * Sends the person's draft and returned time of the week for approval.
     *
     * @return int how many entries were sent
     */
    public function submitWeek(Organization $unit, User $user, CarbonImmutable $start): int
    {
        $context = app(CurrentContext::class);
        $entries = $this->week($unit, $user, $start)
            ->filter(fn (TimeEntry $entry) => $entry->isChangeable() && $context->canWriteTo($entry->organization_id));
        if ($entries->isEmpty()) {
            throw ProjectsException::nothingToSubmit();
        }
        $this->place->transaction($unit, function () use ($entries) {
            foreach ($entries as $entry) {
                $entry->forceFill(['status' => TimeEntry::SUBMITTED, 'submitted_at' => now(), 'version' => $entry->version + 1])->save();
            }
        });

        return $entries->count();
    }

    /**
     * Approves (locks) submitted entries of the project.
     *
     * @param  list<string>  $ids
     * @return Collection<int, TimeEntry>
     */
    public function approve(Project $project, array $ids, User $actor): Collection
    {
        return $this->decide($project, $ids, TimeEntry::APPROVED, null, $actor);
    }

    /**
     * Sends submitted entries back to their person with a note.
     *
     * @param  list<string>  $ids
     * @return Collection<int, TimeEntry>
     */
    public function giveBack(Project $project, array $ids, string $note, User $actor): Collection
    {
        return $this->decide($project, $ids, TimeEntry::RETURNED, $note, $actor);
    }

    /** An approved, unbilled entry opened again (returned to its person), with the reason. */
    public function unlock(Project $project, TimeEntry $entry, int $baseVersion, string $reason, User $actor): TimeEntry
    {
        return $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $entry, $baseVersion, $reason, $actor) {
            $entry = $this->locked($entry, $baseVersion);
            if ($entry->status !== TimeEntry::APPROVED) {
                throw ProjectsException::timeNotApproved();
            }
            $entry->forceFill([
                'status' => TimeEntry::RETURNED, 'return_note' => $reason,
                'decided_at' => now(), 'decided_by' => $actor->getKey(), 'version' => $entry->version + 1,
            ])->save();
            $this->audit->record('projects.time_unlocked', $project, old: ['status' => TimeEntry::APPROVED],
                new: [...$this->values($entry), 'reason' => $reason], actor: $actor, organizationId: $project->organization_id);

            return $entry;
        });
    }

    /** The project's price of one billable hour (none: not billed by hour). */
    public function setRate(Project $project, int $baseVersion, ?int $rateMinor, User $actor): Project
    {
        return $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $baseVersion, $rateMinor, $actor) {
            $fresh = $this->place->query(Project::class, Organization::query()->findOrFail($project->organization_id), [$project->organization_id])
                ->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            if ($fresh->version !== $baseVersion) {
                throw ProjectsException::versionConflict();
            }
            if ($fresh->status === Project::CANCELLED) {
                throw ProjectsException::projectClosed();
            }
            $old = $fresh->hourly_rate_minor;
            $fresh->forceFill(['hourly_rate_minor' => $rateMinor ?: null, 'version' => $fresh->version + 1])->save();
            $this->audit->record('projects.rate_changed', $fresh,
                old: ['hourly_rate_minor' => $old], new: ['hourly_rate_minor' => $fresh->hourly_rate_minor],
                actor: $actor, organizationId: $fresh->organization_id);

            return $fresh;
        });
    }

    /**
     * Billable approved time not billed yet (or only the chosen entries) as a
     * draft invoice in Accounting: one line per task (the project itself for
     * time without a task), in hours at the project's rate. Hours are rounded
     * to thousandths; the entries are billed from then on.
     *
     * @param  list<string>|null  $ids
     * @return array{entries: Collection<int, TimeEntry>, invoice: array{id: string, status: string, total_minor: int}}
     */
    public function bill(Project $project, ?array $ids, string $issueDate, ?string $taxCodeId, User $actor): array
    {
        $rate = (int) $project->hourly_rate_minor;
        if ($rate <= 0) {
            throw ProjectsException::noHourlyRate();
        }

        return $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $ids, $issueDate, $taxCodeId, $actor, $rate) {
            $entries = $this->query($project->organization_id)->where('project_id', $project->getKey())
                ->where('status', TimeEntry::APPROVED)->where('billable', true)->whereNull('invoice_id')
                ->when($ids !== null, fn (Builder $query) => $query->whereKey($ids))
                ->orderBy('worked_on')->lockForUpdate()->get();
            if ($entries->isEmpty()) {
                throw ProjectsException::nothingToBill();
            }
            $titles = $this->query($project->organization_id, Task::class)->whereKey($entries->pluck('task_id')->filter()->unique()->all())->pluck('title', 'id');
            $lines = $entries->groupBy(fn (TimeEntry $entry) => $entry->task_id ?? '')
                ->map(fn (Collection $group, string $taskId) => [
                    'description' => mb_substr($taskId === '' ? $project->name : ($titles[$taskId] ?? $project->name), 0, 255),
                    'quantity_milli' => intdiv($group->sum('minutes') * 1000 + 30, 60),
                    'unit_price_minor' => $rate,
                    'tax_code_id' => $taxCodeId,
                ])->values()->all();
            $invoice = $this->billing->invoice($project, $issueDate, $lines, $actor);
            foreach ($entries as $entry) {
                $entry->forceFill(['invoice_id' => $invoice['id'], 'billed_at' => now(), 'billed_by' => $actor->getKey(), 'version' => $entry->version + 1])->save();
            }
            $this->audit->record('projects.time_billed', $project, new: [
                'invoice' => $invoice['id'], 'entries' => $entries->count(), 'minutes' => (int) $entries->sum('minutes'),
                'hourly_rate_minor' => $rate, 'total_minor' => $invoice['total_minor'],
            ], actor: $actor, organizationId: $project->organization_id);

            return ['entries' => $entries, 'invoice' => $invoice];
        });
    }

    /**
     * Per person: all minutes, billable, waiting for approval, approved and not billed (billable).
     *
     * @param  Collection<int, TimeEntry>  $entries
     * @return list<array{user_id: string, minutes: int, billable: int, waiting: int, to_bill: int}>
     */
    public function summary(Collection $entries): array
    {
        return $entries->groupBy('user_id')->map(fn (Collection $group, string $userId) => [
            'user_id' => $userId,
            'minutes' => (int) $group->sum('minutes'),
            'billable' => (int) $group->where('billable', true)->sum('minutes'),
            'waiting' => (int) $group->where('status', TimeEntry::SUBMITTED)->sum('minutes'),
            'to_bill' => (int) $group->filter(fn (TimeEntry $entry) => $entry->billable && $entry->status === TimeEntry::APPROVED && ! $entry->isBilled())->sum('minutes'),
        ])->values()->all();
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, TimeEntry>
     */
    private function decide(Project $project, array $ids, string $status, ?string $note, User $actor): Collection
    {
        return $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $ids, $status, $note, $actor) {
            $entries = $this->query($project->organization_id)->where('project_id', $project->getKey())
                ->where('status', TimeEntry::SUBMITTED)->whereKey($ids)->lockForUpdate()->get();
            if ($entries->isEmpty()) {
                throw ProjectsException::timeNotWaiting();
            }
            foreach ($entries as $entry) {
                $entry->forceFill([
                    'status' => $status, 'return_note' => $note,
                    'decided_at' => now(), 'decided_by' => $actor->getKey(), 'version' => $entry->version + 1,
                ])->save();
            }
            $this->audit->record($status === TimeEntry::APPROVED ? 'projects.time_approved' : 'projects.time_returned', $project, new: [
                'entries' => $entries->modelKeys(), 'minutes' => (int) $entries->sum('minutes'), 'note' => $note,
            ], actor: $actor, organizationId: $project->organization_id);

            return $entries;
        });
    }

    private function assertTask(Project $project, ?string $taskId): void
    {
        if ($taskId !== null && ! $this->query($project->organization_id, Task::class)->where('project_id', $project->getKey())->whereKey($taskId)->exists()) {
            throw ProjectsException::taskNotFound();
        }
    }

    /** Within the days that may still change (not in the future), and the day's total under the limit. */
    private function assertDay(Organization $unit, Project $project, User $user, string $day, int $minutes, ?string $exceptId): void
    {
        $limits = $this->limits($unit);
        $today = $this->place->today(Organization::query()->findOrFail($project->company_id));
        $date = CarbonImmutable::parse($day, 'UTC');
        if ($date->gt($today)) {
            throw ProjectsException::timeInFuture();
        }
        if ($date->lt($today->subDays($limits['edit_days']))) {
            throw ProjectsException::timeTooOld($limits['edit_days']);
        }
        $used = (int) TimeEntry::inTenantOf($unit)->withoutGlobalScope(OrganizationScope::class)
            ->where('user_id', $user->getKey())->where('worked_on', $date->toDateString())
            ->when($exceptId !== null, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->sum('minutes');
        if ($used + $minutes > $limits['max_day_minutes']) {
            throw ProjectsException::dayTooLong($limits['max_day_minutes'], $used);
        }
    }

    private function lockedProject(Project $project): Project
    {
        $fresh = $this->place->query(Project::class, Organization::query()->findOrFail($project->organization_id), [$project->organization_id])
            ->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
        if (! $fresh->isOpen()) {
            throw ProjectsException::projectClosed();
        }

        return $fresh;
    }

    /** The person's own entry, at the version seen, still theirs to change. */
    private function lockedOwn(Project $project, TimeEntry $entry, int $baseVersion, User $actor): TimeEntry
    {
        if ($entry->user_id !== $actor->getKey()) {
            throw ProjectsException::notYourTime();
        }
        $this->lockedProject($project);
        $fresh = $this->locked($entry, $baseVersion);
        if (! $fresh->isChangeable()) {
            throw ProjectsException::timeLocked();
        }
        if (! $this->changeable($project, $fresh, $actor)) {
            throw ProjectsException::timeTooOld($this->limits(Organization::query()->findOrFail($project->organization_id))['edit_days']);
        }

        return $fresh;
    }

    /** The entry as it is now, at the version seen, and not billed. */
    private function locked(TimeEntry $entry, int $baseVersion): TimeEntry
    {
        /** @var TimeEntry $fresh */
        $fresh = $this->query($entry->organization_id)->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $baseVersion) {
            throw ProjectsException::versionConflict();
        }
        if ($fresh->isBilled()) {
            throw ProjectsException::timeBilled();
        }

        return $fresh;
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function query(string $organizationId, string $model = TimeEntry::class): Builder
    {
        return $model::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $organizationId);
    }

    /**
     * @return array<string, mixed>
     */
    private function values(TimeEntry $entry): array
    {
        return [
            'entry' => $entry->getKey(),
            'user' => $entry->user_id,
            'worked_on' => $entry->worked_on->toDateString(),
            ...$entry->only(['minutes', 'billable', 'status']),
        ];
    }
}
