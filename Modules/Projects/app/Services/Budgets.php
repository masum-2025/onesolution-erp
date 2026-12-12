<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Projects\Contracts\CostSource;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\BudgetLine;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\TimeEntry;

/**
 * A project's budget against its actual cost (PJ-7). The budget is lines by
 * category, in the company's currency. Actual cost is the project's approved
 * time at each person's cost rate of that day (labour), and what other
 * modules spent for the project through the CostSource contract (Expenses,
 * Procurement), skipped while that module is off. Cost in another currency
 * is shown apart and not counted. At the rule projects.budget_warn_percent
 * the budget warns; over 100% it is over. Only projects.bill and
 * payroll.view see it (labour cost shows the cost rates); projects.bill
 * changes it, audited.
 */
class Budgets
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const OVER = 'over';

    public function __construct(
        private Workplace $place,
        private CostRates $rates,
        private ModuleResolver $modules,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    public function sees(Project $project, User $user): bool
    {
        $unit = Organization::query()->findOrFail($project->organization_id);

        return Gate::forUser($user)->allows('projects.bill', $unit) || Gate::forUser($user)->allows('payroll.view', $unit);
    }

    public function canEdit(Project $project, User $user): bool
    {
        return $project->status !== Project::CANCELLED
            && app(CurrentContext::class)->canWriteTo($project->organization_id)
            && Gate::forUser($user)->allows('projects.bill', Organization::query()->findOrFail($project->organization_id));
    }

    /**
     * @return array{warn_percent: int, max_lines: int}
     */
    public function limits(Project $project): array
    {
        $context = $this->contexts->forOrganization(Organization::query()->findOrFail($project->organization_id));

        return [
            'warn_percent' => (int) $this->rules->get('projects.budget_warn_percent', $context),
            'max_lines' => (int) $this->rules->get('projects.max_budget_lines', $context),
        ];
    }

    /**
     * @return Collection<int, BudgetLine>
     */
    public function lines(Project $project): Collection
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())
            ->orderBy('sort_order')->orderBy('created_at')->orderBy('id')->get();
    }

    public function find(Project $project, string $id): BudgetLine
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())->whereKey($id)->first()
            ?? throw ProjectsException::budgetLineNotFound();
    }

    /**
     * @param  array{category: string, amount_minor: int, note?: string|null, op_id?: string|null}  $data
     */
    public function add(Project $project, array $data, User $actor): BudgetLine
    {
        return $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $data, $actor) {
            $project = $this->lockedProject($project);
            if (! empty($data['op_id'])) {
                $again = $this->query($project->organization_id)->where('project_id', $project->getKey())->where('op_id', $data['op_id'])->first();
                if ($again !== null) {
                    return $again;
                }
            }
            $count = $this->query($project->organization_id)->where('project_id', $project->getKey())->count();
            $max = $this->limits($project)['max_lines'];
            if ($count >= $max) {
                throw ProjectsException::tooManyBudgetLines($max);
            }
            $line = $this->query($project->organization_id)->create([
                'organization_id' => $project->organization_id,
                'project_id' => $project->getKey(),
                'category' => trim((string) $data['category']),
                'note' => ($data['note'] ?? null) ?: null,
                'amount_minor' => (int) $data['amount_minor'],
                'currency' => $this->place->currency(Organization::query()->findOrFail($project->company_id)),
                'sort_order' => $count + 1,
                'op_id' => ($data['op_id'] ?? null) ?: null,
                'created_by' => $actor->getKey(),
                'version' => 1,
            ]);
            $this->audit->record('projects.budget_changed', $project, new: $this->values($line), actor: $actor, organizationId: $project->organization_id);

            return $line;
        });
    }

    /**
     * @param  array<string, mixed>  $data  category, amount_minor, note
     */
    public function change(Project $project, BudgetLine $line, int $baseVersion, array $data, User $actor): BudgetLine
    {
        return $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $line, $baseVersion, $data, $actor) {
            $this->lockedProject($project);
            $fresh = $this->locked($line, $baseVersion);
            $old = $this->values($fresh);
            if (array_key_exists('category', $data)) {
                $data['category'] = trim((string) $data['category']);
            }
            $fresh->forceFill([...collect($data)->only(['category', 'amount_minor', 'note'])->all(), 'version' => $fresh->version + 1])->save();
            $this->audit->record('projects.budget_changed', $project, old: $old, new: $this->values($fresh), actor: $actor, organizationId: $project->organization_id);

            return $fresh;
        });
    }

    public function remove(Project $project, BudgetLine $line, int $baseVersion, User $actor): void
    {
        $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $line, $baseVersion, $actor) {
            $this->lockedProject($project);
            $fresh = $this->locked($line, $baseVersion);
            $fresh->delete();
            $this->audit->record('projects.budget_changed', $project, old: $this->values($fresh), actor: $actor, organizationId: $project->organization_id);
        });
    }

    /**
     * Budget, spent, left and % used per category and in all, with the labour
     * time behind the cost, each cost from other modules, and cost in another
     * currency (not counted).
     *
     * @return array<string, mixed>
     */
    public function summary(Project $project, ?Collection $lines = null): array
    {
        $company = Organization::query()->findOrFail($project->company_id);
        $currency = $this->place->currency($company);
        $warn = $this->limits($project)['warn_percent'];
        $lines ??= $this->lines($project);
        $budget = [];
        foreach ($lines as $line) {
            if ($line->currency === $currency) {
                $budget[$line->category] = ($budget[$line->category] ?? 0) + $line->amount_minor;
            }
        }

        $labour = $this->labour($project, $company);
        $spent = $labour['cost_minor'] > 0 ? [BudgetLine::LABOUR => $labour['cost_minor']] : [];
        $items = [];
        $elsewhere = [];
        foreach ($this->costs($project, $company) as $row) {
            if ($row['currency'] !== $currency) {
                $elsewhere[$row['currency']] = [
                    'currency' => $row['currency'],
                    'amount_minor' => ($elsewhere[$row['currency']]['amount_minor'] ?? 0) + $row['amount_minor'],
                    'count' => ($elsewhere[$row['currency']]['count'] ?? 0) + 1,
                ];

                continue;
            }
            $spent[$row['category']] = ($spent[$row['category']] ?? 0) + $row['amount_minor'];
            $items[] = $row;
        }

        $categories = [];
        foreach (array_unique([...array_keys($budget), ...array_keys($spent)]) as $category) {
            $categories[] = ['category' => (string) $category, ...$this->figures($budget[$category] ?? 0, $spent[$category] ?? 0, $warn)];
        }
        usort($items, fn (array $a, array $b) => strcmp($b['on'], $a['on']));

        return [
            'currency_code' => $currency,
            'warn_percent' => $warn,
            'total' => $this->figures(array_sum($budget), array_sum($spent), $warn),
            'categories' => $categories,
            'labour' => $labour,
            'costs' => array_slice($items, 0, 500),
            'other_currencies' => array_values($elsewhere),
        ];
    }

    /**
     * Open projects with a budget at the unit and below that the person sees,
     * warning or over.
     */
    public function needingAttention(Organization $unit, User $user): int
    {
        $units = $this->place->subtreeIds($unit);
        $ids = $this->place->query(BudgetLine::class, $unit, $units)->distinct()->limit(200)->pluck('project_id')->all();
        if ($ids === []) {
            return 0;
        }

        return $this->place->query(Project::class, $unit, $units)->whereKey($ids)->whereIn('status', Project::OPEN)->get()
            ->filter(fn (Project $project) => $this->sees($project, $user) && $this->summary($project)['total']['state'] !== self::OK)
            ->count();
    }

    /**
     * Approved time at each person's cost rate of the day; time of a person
     * with no rate that day is counted as unpriced.
     *
     * @return array{approved_minutes: int, unpriced_minutes: int, cost_minor: int}
     */
    private function labour(Project $project, Organization $company): array
    {
        $entries = TimeEntry::inTenantOf($project->organization_id)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $project->organization_id)->where('project_id', $project->getKey())
            ->where('status', TimeEntry::APPROVED)->get(['user_id', 'worked_on', 'minutes']);
        $rates = $this->rates->forPeople($company, $entries->pluck('user_id')->unique()->values()->all());
        $cost = 0;
        $unpriced = 0;
        foreach ($entries as $entry) {
            $rate = $rates->get($entry->user_id, collect())->last(fn ($rate) => $rate->valid_from->lte($entry->worked_on));
            if ($rate === null) {
                $unpriced += $entry->minutes;

                continue;
            }
            $cost += intdiv($entry->minutes * $rate->rate_minor + 30, 60);
        }

        return ['approved_minutes' => (int) $entries->sum('minutes'), 'unpriced_minutes' => $unpriced, 'cost_minor' => $cost];
    }

    /**
     * What other modules (on for the company) spent for the project.
     *
     * @return list<array{module: string, category: string, label: string, reference: string|null, on: string, amount_minor: int, currency: string}>
     */
    private function costs(Project $project, Organization $company): array
    {
        $rows = [];
        foreach (app()->tagged('projects.cost_sources') as $source) {
            if (! $source instanceof CostSource || ! $this->modules->isEnabled($source->module(), $company)) {
                continue;
            }
            foreach ($source->costsFor($company, $project->getKey()) as $row) {
                $rows[] = [
                    'module' => $source->module(),
                    'category' => in_array($row['category'], BudgetLine::CATEGORIES, true) ? $row['category'] : BudgetLine::OTHER,
                    'label' => (string) $row['label'],
                    'reference' => $row['reference'] ?? null,
                    'on' => (string) $row['on'],
                    'amount_minor' => (int) $row['amount_minor'],
                    'currency' => (string) $row['currency'],
                ];
            }
        }

        return $rows;
    }

    /**
     * @return array{budget_minor: int, spent_minor: int, left_minor: int, percent: int|null, state: string}
     */
    private function figures(int $budget, int $spent, int $warn): array
    {
        $percent = $budget > 0 ? intdiv($spent * 100, $budget) : null;
        $state = match (true) {
            $budget === 0 => $spent > 0 ? self::OVER : self::OK,
            $spent > $budget => self::OVER,
            $percent >= $warn => self::WARN,
            default => self::OK,
        };

        return ['budget_minor' => $budget, 'spent_minor' => $spent, 'left_minor' => $budget - $spent, 'percent' => $percent, 'state' => $state];
    }

    private function lockedProject(Project $project): Project
    {
        $fresh = $this->place->query(Project::class, Organization::query()->findOrFail($project->organization_id), [$project->organization_id])
            ->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->status === Project::CANCELLED) {
            throw ProjectsException::projectClosed();
        }

        return $fresh;
    }

    private function locked(BudgetLine $line, int $baseVersion): BudgetLine
    {
        /** @var BudgetLine $fresh */
        $fresh = $this->query($line->organization_id)->whereKey($line->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $baseVersion) {
            throw ProjectsException::versionConflict();
        }

        return $fresh;
    }

    private function query(string $organizationId): Builder
    {
        return BudgetLine::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $organizationId);
    }

    /**
     * @return array<string, mixed>
     */
    private function values(BudgetLine $line): array
    {
        return ['line' => $line->getKey(), ...$line->only(['category', 'amount_minor', 'currency', 'note'])];
    }
}
