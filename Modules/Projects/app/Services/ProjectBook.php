<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use App\Platform\Tenancy\Services\OrganizationSettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\Member;
use Modules\Projects\Models\Milestone;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\Sequence;
use Modules\Projects\Models\Template;
use Modules\Projects\Models\TemplateMilestone;

/**
 * Projects for clients (PRJ-1). A company or a branch opens one for a
 * client, numbered per company and year (prefix: rule
 * projects.number_prefix), optionally from a template whose steps become
 * its tasks (due the template's days after the start). It moves planned →
 * active ⇄ on hold → done, or is cancelled; done and cancelled ones may be
 * reopened (with a reason). Never deleted; every change audited.
 */
class ProjectBook
{
    /** step => [from statuses, to status, reason needed]. */
    public const STEPS = [
        'start' => [[Project::PLANNED], Project::ACTIVE, false],
        'hold' => [[Project::ACTIVE], Project::ON_HOLD, true],
        'resume' => [[Project::ON_HOLD], Project::ACTIVE, false],
        'finish' => [[Project::ACTIVE, Project::ON_HOLD], Project::DONE, false],
        'cancel' => [[Project::PLANNED, Project::ACTIVE, Project::ON_HOLD], Project::CANCELLED, true],
        'reopen' => [[Project::DONE, Project::CANCELLED], Project::ACTIVE, true],
    ];

    public function __construct(
        private Workplace $place,
        private Templates $templates,
        private Clients $clients,
        private People $people,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private OrganizationSettingsResolver $settings,
        private AuditLogger $audit,
        private Teams $teams,
        private Planting $planting,
    ) {}

    /**
     * Projects at the unit and below, newest first.
     *
     * @param  array{status?: string|null, manager_id?: string|null, client_contact_id?: string|null, q?: string|null, only?: list<string>}  $filters  only: just these projects (a team's, PJ-2)
     * @return Collection<int, Project>
     */
    public function list(Organization $unit, array $filters = [], int $limit = 500): Collection
    {
        $needle = trim((string) ($filters['q'] ?? ''));

        return $this->place->query(Project::class, $unit, $this->place->subtreeIds($unit))
            ->when(array_key_exists('only', $filters), fn ($query) => $query->whereKey($filters['only']))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['manager_id'] ?? null, fn ($query, $manager) => $query->where('manager_id', $manager))
            ->when($filters['client_contact_id'] ?? null, fn ($query, $client) => $query->where('client_contact_id', $client))
            ->when($needle !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->whereLike('name', '%'.addcslashes($needle, '%_\\').'%')
                ->orWhereLike('code', '%'.addcslashes($needle, '%_\\').'%')
                ->orWhereLike('client_name', '%'.addcslashes($needle, '%_\\').'%')))
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get();
    }

    public function find(Organization $unit, string $id): Project
    {
        return $this->place->query(Project::class, $unit, $this->place->subtreeIds($unit))->whereKey($id)->first()
            ?? throw ProjectsException::projectNotFound();
    }

    /**
     * Open a project at a company or branch, with its template's tasks. A
     * project template (PJ-4) also brings its milestones (their share of the
     * price given), its length (the due day, unless given) and the team
     * chosen for its roles; the project keeps the template's version.
     *
     * @param  array{name: string, client_contact_id?: string|null, client_name?: string|null, template_id?: string|null, service?: string|null, manager_id?: string|null, starts_on: string, due_on?: string|null, description?: string|null, price_minor?: int|null, team?: list<array{user_id: string, role: string}>}  $data
     */
    public function open(Organization $unit, array $data, User $actor): Project
    {
        $this->place->assertWorkplace($unit);
        $company = $this->place->companyOf($unit);
        $template = empty($data['template_id']) ? null : $this->templates->find($unit, (string) $data['template_id']);
        $full = $template?->kind === Template::PROJECT;
        $start = CarbonImmutable::parse($data['starts_on'], 'UTC');
        if ($full && empty($data['due_on']) && $template->planned_days) {
            $data['due_on'] = $start->addDays($template->planned_days)->toDateString();
        }
        $this->checkDates($data['starts_on'], $data['due_on'] ?? null);
        $this->checkManager($unit, $data['manager_id'] ?? null);
        $steps = $template === null ? collect() : $this->templates->steps($template);
        $milestones = $full ? $this->templates->milestones($template) : collect();
        $context = $this->contexts->forOrganization($unit);
        $max = (int) $this->rules->get('projects.max_tasks', $context);
        if ($steps->count() > $max) {
            throw ProjectsException::tooManyTasks($max);
        }
        $maxMilestones = (int) $this->rules->get('projects.max_milestones', $context);
        if ($milestones->count() > $maxMilestones) {
            throw ProjectsException::tooManyMilestones($maxMilestones);
        }
        $team = $this->checkTeam($unit, $data['team'] ?? [], $data['manager_id'] ?? null);
        $client = $this->clients->resolve($company, $unit, $data['client_contact_id'] ?? null, $data['client_name'] ?? null, $actor);
        $locale = (string) ($this->settings->values($company)['default_locale'] ?? app()->getLocale());

        return $this->place->transaction($unit, function () use ($unit, $company, $data, $template, $steps, $milestones, $team, $start, $client, $locale, $actor) {
            $project = new Project([
                ...array_intersect_key($data, array_flip(['name', 'service', 'manager_id', 'starts_on', 'due_on', 'description'])),
                ...$client,
                'service' => $data['service'] ?? ($template?->service),
                'organization_id' => $unit->getKey(),
                'company_id' => $company->getKey(),
                'code' => $this->nextCode($unit, $company, $data['starts_on']),
                'template_id' => $template?->getKey(),
                'template_version' => $template?->version,
                'status' => Project::PLANNED,
                'created_by' => $actor->getKey(),
                'version' => 1,
            ]);
            $project->save();

            $milestoneIds = $this->plantMilestones($project, $company, $milestones, $start, (int) ($data['price_minor'] ?? 0), $locale, $actor);
            $this->planting->plant($project, $steps, $start, $locale, $actor, $milestoneIds);

            $this->audit->record('projects.project_opened', $project, new: [...$this->values($project), 'tasks' => $steps->count(),
                'milestones' => count($milestoneIds), 'template_version' => $project->template_version], actor: $actor, organizationId: $unit->getKey());
            $this->teams->keepManager($project, $actor);
            foreach ($team as $member) {
                $this->teams->add($project, $member['user_id'], $member['role'], null, $actor);
            }

            return $project;
        });
    }

    /**
     * The template's milestones for the project: due their days after the
     * start, each its share of the price (the last takes what rounding left).
     *
     * @param  Collection<int, TemplateMilestone>  $milestones
     * @return array<int, string> template milestone number => project milestone id
     */
    private function plantMilestones(Project $project, Organization $company, Collection $milestones, CarbonImmutable $start, int $price, string $locale, User $actor): array
    {
        if ($milestones->isEmpty()) {
            return [];
        }
        $currency = $this->place->currency($company);
        $amounts = $milestones->map(fn (TemplateMilestone $milestone) => intdiv($price * $milestone->share_bp, 10000))->all();
        if ($price > 0 && $milestones->sum('share_bp') === 10000) {
            $amounts[count($amounts) - 1] += $price - array_sum($amounts);
        }
        $ids = [];
        foreach ($milestones->values() as $index => $milestone) {
            $ids[$milestone->sort_order] = Milestone::inTenantOf($project->organization_id)->withoutGlobalScope(OrganizationScope::class)->create([
                'organization_id' => $project->organization_id,
                'project_id' => $project->getKey(),
                'title' => mb_substr($milestone->textIn('title', $locale), 0, 200),
                'due_on' => $start->addDays($milestone->due_after_days)->toDateString(),
                'amount_minor' => $amounts[$index],
                'currency_code' => $currency,
                'status' => Milestone::OPEN,
                'created_by' => $actor->getKey(),
                'version' => 1,
            ])->getKey();
        }

        return $ids;
    }

    /**
     * The team chosen for the template's roles: each once, may join as that
     * role here (checked before anything is made), not the manager again.
     *
     * @param  list<array{user_id: string, role: string}>  $team
     * @return list<array{user_id: string, role: string}>
     */
    private function checkTeam(Organization $unit, array $team, ?string $managerId): array
    {
        $team = collect($team)->reject(fn (array $member) => $member['user_id'] === $managerId)->unique('user_id')->values();
        if ($team->isEmpty()) {
            return [];
        }
        $max = (int) $this->rules->get('projects.max_team_size', $this->contexts->forOrganization($unit));
        if ($team->count() + ($managerId === null ? 0 : 1) > $max) {
            throw ProjectsException::teamFull($max);
        }
        $workers = $this->people->teamable($unit, false)->map(fn (User $user) => $user->getKey())->all();
        $viewers = $this->people->teamable($unit, true)->map(fn (User $user) => $user->getKey())->all();
        foreach ($team as $member) {
            if (! in_array($member['user_id'], $member['role'] === Member::VIEWER ? $viewers : $workers, true)) {
                throw ProjectsException::notTeamable();
            }
        }

        return $team->all();
    }

    /**
     * Name, client, service, manager, days, description.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Organization $unit, Project $project, int $baseVersion, array $data, User $actor): Project
    {
        $at = Organization::query()->findOrFail($project->organization_id);
        $company = Organization::query()->findOrFail($project->company_id);
        if (array_key_exists('manager_id', $data)) {
            $this->checkManager($at, $data['manager_id']);
        }
        $this->checkDates($data['starts_on'] ?? $project->starts_on->toDateString(), array_key_exists('due_on', $data) ? $data['due_on'] : $project->due_on?->toDateString());
        $client = array_key_exists('client_contact_id', $data) || array_key_exists('client_name', $data)
            ? $this->clients->resolve($company, $at, $data['client_contact_id'] ?? null, $data['client_name'] ?? null, $actor)
            : [];

        return $this->place->transaction($unit, function () use ($project, $baseVersion, $data, $client, $actor) {
            $project = $this->locked($project, $baseVersion);
            $old = $this->values($project);
            $project->fill([...array_intersect_key($data, array_flip(['name', 'service', 'manager_id', 'starts_on', 'due_on', 'description'])), ...$client]);
            if (! $project->isDirty()) {
                return $project;
            }
            $project->version++;
            $project->save();
            $this->audit->record('projects.project_changed', $project, old: $old, new: $this->values($project), actor: $actor, organizationId: $project->organization_id);
            $this->teams->keepManager($project, $actor);

            return $project;
        });
    }

    /** start, hold, resume, finish, cancel or reopen (hold, cancel and reopen with a reason). */
    public function step(Organization $unit, Project $project, string $step, int $baseVersion, ?string $reason, User $actor): Project
    {
        [$from, $to, $needsReason] = self::STEPS[$step];

        return $this->place->transaction($unit, function () use ($project, $step, $from, $to, $needsReason, $baseVersion, $reason, $actor) {
            $project = $this->locked($project, $baseVersion);
            if (! in_array($project->status, $from, true)) {
                throw ProjectsException::wrongStep($project->status);
            }
            $old = $project->status;
            $company = Organization::query()->findOrFail($project->company_id);
            $project->forceFill([
                'status' => $to,
                'status_reason' => $needsReason ? $reason : null,
                'finished_on' => $to === Project::DONE ? $this->place->today($company)->toDateString() : ($to === Project::ACTIVE ? null : $project->finished_on?->toDateString()),
                'version' => $project->version + 1,
            ])->save();
            $this->audit->record("projects.project_{$step}", $project, old: ['status' => $old], new: ['status' => $to], reason: $reason,
                actor: $actor, organizationId: $project->organization_id);

            return $project;
        });
    }

    private function nextCode(Organization $unit, Organization $company, string $on): string
    {
        $year = (int) substr($on, 0, 4);
        $sequence = $this->place->query(Sequence::class, $unit, [$company->getKey()])->where('year', $year)->lockForUpdate()->first();
        if ($sequence === null) {
            $sequence = Sequence::inTenantOf($unit)->withoutGlobalScope(OrganizationScope::class)->make();
            $sequence->fill(['organization_id' => $company->getKey(), 'year' => $year, 'last_number' => 0]);
        }
        $sequence->last_number++;
        $sequence->save();
        $prefix = (string) $this->rules->get('projects.number_prefix', $this->contexts->forOrganization($company));

        return sprintf('%s-%d-%04d', $prefix, $year, $sequence->last_number);
    }

    private function checkDates(string $startsOn, ?string $dueOn): void
    {
        if ($dueOn !== null && $dueOn < $startsOn) {
            throw ProjectsException::datesOrder();
        }
    }

    private function checkManager(Organization $unit, ?string $managerId): void
    {
        if ($managerId !== null && ! $this->people->allAssignable($unit, [$managerId])) {
            throw ProjectsException::notAssignable();
        }
    }

    private function locked(Project $project, int $baseVersion): Project
    {
        /** @var Project $fresh */
        $fresh = $this->place->query(Project::class, Organization::query()->findOrFail($project->organization_id), [$project->organization_id])
            ->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $baseVersion) {
            throw ProjectsException::versionConflict();
        }

        return $fresh;
    }

    /**
     * @return array<string, mixed>
     */
    private function values(Project $project): array
    {
        return [
            ...$project->only(['code', 'name', 'client_contact_id', 'client_name', 'service', 'manager_id', 'status']),
            'starts_on' => $project->starts_on?->toDateString(),
            'due_on' => $project->due_on?->toDateString(),
        ];
    }
}
