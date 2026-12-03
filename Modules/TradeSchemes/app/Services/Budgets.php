<?php

namespace Modules\TradeSchemes\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Support\MoneyText;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Services\Stock;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Models\Budget;

/**
 * Trade budgets: money for a territory and / or a category (brand) for a
 * period. Schemes draw from one; what they cost accrues as goods go out
 * (Accruals). A budget is never cut below what it has accrued; closed, its
 * schemes give no more where the budget check blocks. Every change is in
 * the audit log.
 */
class Budgets
{
    private const FIELDS = ['territory_id', 'category_id', 'starts_on', 'ends_on', 'amount_minor', 'note'];

    public function __construct(
        private SchemeBooks $books,
        private Accruals $accruals,
        private Stock $stock,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  array{status?: ?string, territory_id?: ?string, category_id?: ?string, on?: ?string}  $filters
     * @return Builder<Budget>
     */
    public function list(Organization $company, array $unitIds, array $filters): Builder
    {
        return $this->books->query(Budget::class, $company)->whereIn('unit_id', $unitIds)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['territory_id'] ?? null, fn ($query, $id) => $query->where('territory_id', $id))
            ->when($filters['category_id'] ?? null, fn ($query, $id) => $query->where('category_id', $id))
            ->when($filters['on'] ?? null, fn ($query, $day) => $query->where('starts_on', '<=', $day)->where('ends_on', '>=', $day))
            ->orderByDesc('starts_on')->orderBy('id');
    }

    /** @param  list<string>  $unitIds */
    public function find(Organization $company, array $unitIds, string $id): Budget
    {
        return $this->books->query(Budget::class, $company)->whereIn('unit_id', $unitIds)->whereKey($id)->first()
            ?? throw TradeSchemesException::notFound('budget');
    }

    /** @param  array<string, mixed>  $data  Validated by BudgetRequest; the territory checked by the caller. */
    public function create(Organization $company, Organization $unit, array $data, User $actor): Budget
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(Budget::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        $budget = new Budget([
            'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'currency' => $this->books->currency($company),
            ...array_intersect_key($data, array_flip(self::FIELDS)), 'status' => 'active', 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
        ]);
        $budget->putTexts('name', $data['name']);
        $this->check($company, $budget);
        $budget->save();
        $this->audit->record('trade_schemes.budget_created', $budget, new: $this->values($budget), actor: $actor, organizationId: $company->getKey());

        return $budget;
    }

    /** @param  array<string, mixed>  $data */
    public function update(Organization $company, Budget $budget, array $data, User $actor): Budget
    {
        return $this->books->transaction($company, function () use ($company, $budget, $data, $actor) {
            $budget = $this->books->locked($company, $budget, (int) $data['base_version'], ['active']);
            $old = $this->values($budget);
            $budget->fill(array_intersect_key($data, array_flip(self::FIELDS)));
            if (isset($data['name'])) {
                $budget->putTexts('name', $data['name']);
            }
            $this->check($company, $budget);
            $accrued = $this->accruals->totals($company, 'budget_id', [(string) $budget->getKey()])[(string) $budget->getKey()] ?? 0;
            if ($budget->amount_minor < $accrued) {
                throw TradeSchemesException::belowAccrued(MoneyText::shown($accrued, $budget->currency, app()->getLocale()));
            }
            $budget->version++;
            $budget->save();
            $this->audit->record('trade_schemes.budget_updated', $budget, old: $old, new: $this->values($budget), actor: $actor, organizationId: $company->getKey());

            return $budget;
        });
    }

    public function close(Organization $company, Budget $budget, int $baseVersion, ?string $reason, User $actor): Budget
    {
        return $this->books->transaction($company, function () use ($company, $budget, $baseVersion, $reason, $actor) {
            $budget = $this->books->locked($company, $budget, $baseVersion, ['active']);
            $old = $this->values($budget);
            $budget->fill(['status' => 'closed', 'note' => $reason ?? $budget->note]);
            $budget->version++;
            $budget->save();
            $this->audit->record('trade_schemes.budget_close', $budget, old: $old, new: $this->values($budget), actor: $actor, organizationId: $company->getKey());

            return $budget;
        });
    }

    private function check(Organization $company, Budget $budget): void
    {
        if ($budget->ends_on->lessThan($budget->starts_on)) {
            throw ValidationException::withMessages(['ends_on' => __('trade_schemes::trade_schemes.validation.ends_before_start')]);
        }
        if ($budget->category_id !== null && ! array_key_exists($budget->category_id, $this->stock->categories($company))) {
            throw ValidationException::withMessages(['category_id' => __('trade_schemes::trade_schemes.validation.category_unknown')]);
        }
    }

    /** @return array<string, mixed> */
    private function values(Budget $budget): array
    {
        return [
            'name' => $budget->texts('name'), 'status' => $budget->status, 'territory_id' => $budget->territory_id, 'category_id' => $budget->category_id,
            'starts_on' => $budget->starts_on?->toDateString(), 'ends_on' => $budget->ends_on?->toDateString(),
            'amount_minor' => $budget->amount_minor, 'currency' => $budget->currency,
        ];
    }
}
