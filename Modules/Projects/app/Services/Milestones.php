<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\Milestone;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Task;

/**
 * A project's milestones (PJ-3): points of the project with a due day and
 * a share of the price, in the company's currency. Tasks may belong to
 * one; its progress is its done tasks of all its tasks. Who runs the
 * project's tasks keeps them while the project is open. "Bill" makes a
 * draft invoice for the milestone in Accounting (the same path as the
 * project's other invoices); from then on the milestone no longer changes,
 * the money being Accounting's. Every change is audited.
 */
class Milestones
{
    public function __construct(
        private Workplace $place,
        private Billing $billing,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /**
     * By due day (none last), then as they were made.
     *
     * @return Collection<int, Milestone>
     */
    public function of(Project $project): Collection
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())
            ->orderBy('created_at')->orderBy('id')->get()
            ->sortBy(fn (Milestone $milestone) => [$milestone->due_on === null ? 1 : 0, $milestone->due_on?->toDateString() ?? ''])->values();
    }

    public function find(Project $project, string $id): Milestone
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())->whereKey($id)->first()
            ?? throw ProjectsException::milestoneNotFound();
    }

    /** A task may be put only in a milestone of its own project. */
    public function assertOf(Project $project, ?string $id): void
    {
        if ($id !== null && ! $this->query($project->organization_id)->where('project_id', $project->getKey())->whereKey($id)->exists()) {
            throw ProjectsException::milestoneNotFound();
        }
    }

    /**
     * Tasks per milestone: all and done.
     *
     * @param  list<string>  $projectIds
     * @return array<string, array{total: int, done: int}>
     */
    public function progress(string $organizationId, array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        return Task::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)
            ->whereIn('project_id', $projectIds)->whereNotNull('milestone_id')->get(['milestone_id', 'status'])
            ->groupBy('milestone_id')
            ->map(fn (Collection $tasks) => ['total' => $tasks->count(), 'done' => $tasks->where('status', Task::DONE)->count()])
            ->all();
    }

    /**
     * Whether the person may bill the project's milestones: projects.bill at its
     * unit, accounting.sell at the company, books kept and the client in CRM.
     */
    public function billable(Project $project, User $user): bool
    {
        if ($project->status === Project::CANCELLED || ! app(CurrentContext::class)->canWriteTo($project->organization_id)) {
            return false;
        }
        $state = $this->billing->state($project);

        return $state['books'] && $state['client_in_crm']
            && Gate::forUser($user)->allows('projects.bill', Organization::query()->findOrFail($project->organization_id))
            && Gate::forUser($user)->allows('accounting.sell', Organization::query()->findOrFail($project->company_id));
    }

    /**
     * @param  array{title: string, due_on?: string|null, amount_minor?: int|null, op_id?: string|null}  $data
     */
    public function add(Project $project, array $data, User $actor): Milestone
    {
        $unit = Organization::query()->findOrFail($project->organization_id);
        $currency = $this->place->currency(Organization::query()->findOrFail($project->company_id));

        return $this->place->transaction($unit, function () use ($unit, $project, $data, $currency, $actor) {
            $project = $this->lockedProject($project);
            if (! empty($data['op_id'])) {
                $again = $this->query($project->organization_id)->where('project_id', $project->getKey())->where('op_id', $data['op_id'])->first();
                if ($again !== null) {
                    return $again;
                }
            }
            $max = (int) $this->rules->get('projects.max_milestones', $this->contexts->forOrganization($unit));
            if ($this->query($project->organization_id)->where('project_id', $project->getKey())->count() >= $max) {
                throw ProjectsException::tooManyMilestones($max);
            }
            $milestone = $this->query($project->organization_id)->create([
                'organization_id' => $project->organization_id,
                'project_id' => $project->getKey(),
                'title' => $data['title'],
                'due_on' => $data['due_on'] ?? null,
                'amount_minor' => (int) ($data['amount_minor'] ?? 0),
                'currency_code' => $currency,
                'status' => Milestone::OPEN,
                'op_id' => ($data['op_id'] ?? null) ?: null,
                'created_by' => $actor->getKey(),
                'version' => 1,
            ]);
            $this->audit->record('projects.milestone_added', $project, new: $this->values($milestone), actor: $actor, organizationId: $project->organization_id);

            return $milestone;
        });
    }

    /**
     * Title, due day, amount; not once billed.
     *
     * @param  array<string, mixed>  $data
     */
    public function change(Project $project, Milestone $milestone, int $baseVersion, array $data, User $actor): Milestone
    {
        return $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $milestone, $baseVersion, $data, $actor) {
            $project = $this->lockedProject($project);
            $milestone = $this->locked($milestone, $baseVersion);
            $old = $this->values($milestone);
            $milestone->fill(array_intersect_key($data, array_flip(['title', 'due_on', 'amount_minor'])));
            if (! $milestone->isDirty()) {
                return $milestone;
            }
            $milestone->version++;
            $milestone->save();
            $this->audit->record('projects.milestone_changed', $project, old: $old, new: $this->values($milestone), actor: $actor, organizationId: $project->organization_id);

            return $milestone;
        });
    }

    /** Reached (done) or open again; not once billed. */
    public function mark(Project $project, Milestone $milestone, string $status, int $baseVersion, User $actor): Milestone
    {
        return $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $milestone, $status, $baseVersion, $actor) {
            $project = $this->lockedProject($project);
            $milestone = $this->locked($milestone, $baseVersion);
            if ($milestone->status === $status) {
                return $milestone;
            }
            $old = $milestone->status;
            $done = $status === Milestone::DONE;
            $milestone->forceFill([
                'status' => $status,
                'done_at' => $done ? now() : null,
                'done_by' => $done ? $actor->getKey() : null,
                'version' => $milestone->version + 1,
            ])->save();
            $this->audit->record('projects.milestone_status', $project, old: ['milestone' => $milestone->getKey(), 'status' => $old],
                new: ['milestone' => $milestone->getKey(), 'status' => $status], actor: $actor, organizationId: $project->organization_id);

            return $milestone;
        });
    }

    /** Not once billed; its tasks stay, without a milestone. */
    public function remove(Project $project, Milestone $milestone, int $baseVersion, User $actor): void
    {
        $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $milestone, $baseVersion, $actor) {
            $project = $this->lockedProject($project);
            $milestone = $this->locked($milestone, $baseVersion);
            // The tasks' version moves too: an offline change made before this meets a newer task.
            Task::inTenantOf($project->organization_id)->withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $project->organization_id)->where('milestone_id', $milestone->getKey())
                ->increment('version', 1, ['milestone_id' => null]);
            $milestone->delete();
            $this->audit->record('projects.milestone_removed', $project, old: $this->values($milestone), actor: $actor, organizationId: $project->organization_id);
        });
    }

    /**
     * A draft invoice for the milestone's amount in Accounting (one line, the
     * milestone's title); the milestone is billed from then on. Also after the
     * project is done; not when cancelled (Billing refuses it).
     *
     * @return array{milestone: Milestone, invoice: array{id: string, status: string, total_minor: int}}
     */
    public function bill(Project $project, Milestone $milestone, int $baseVersion, string $issueDate, ?string $taxCodeId, User $actor): array
    {
        return $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $milestone, $baseVersion, $issueDate, $taxCodeId, $actor) {
            $milestone = $this->locked($milestone, $baseVersion);
            if ($milestone->amount_minor <= 0) {
                throw ProjectsException::milestoneNoAmount();
            }
            $invoice = $this->billing->invoice($project, $issueDate, [[
                'description' => mb_substr($milestone->title, 0, 255),
                'quantity_milli' => 1000,
                'unit_price_minor' => $milestone->amount_minor,
                'tax_code_id' => $taxCodeId,
            ]], $actor);
            $milestone->forceFill([
                'status' => Milestone::BILLED,
                'done_at' => $milestone->done_at ?? now(),
                'done_by' => $milestone->done_by ?? $actor->getKey(),
                'invoice_id' => $invoice['id'],
                'billed_at' => now(),
                'billed_by' => $actor->getKey(),
                'version' => $milestone->version + 1,
            ])->save();
            $this->audit->record('projects.milestone_billed', $project,
                new: [...$this->values($milestone), 'invoice' => $invoice['id'], 'total_minor' => $invoice['total_minor']],
                actor: $actor, organizationId: $project->organization_id);

            return ['milestone' => $milestone, 'invoice' => $invoice];
        });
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

    /** The milestone as it is now, at the version seen, and not billed. */
    private function locked(Milestone $milestone, int $baseVersion): Milestone
    {
        /** @var Milestone $fresh */
        $fresh = $this->query($milestone->organization_id)->whereKey($milestone->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $baseVersion) {
            throw ProjectsException::versionConflict();
        }
        if ($fresh->isBilled()) {
            throw ProjectsException::milestoneBilled();
        }

        return $fresh;
    }

    /**
     * @return Builder<Milestone>
     */
    private function query(string $organizationId): Builder
    {
        return Milestone::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $organizationId);
    }

    /**
     * @return array<string, mixed>
     */
    private function values(Milestone $milestone): array
    {
        return [
            'milestone' => $milestone->getKey(),
            ...$milestone->only(['title', 'amount_minor', 'currency_code', 'status']),
            'due_on' => $milestone->due_on?->toDateString(),
        ];
    }
}
