<?php

namespace Modules\TradeSchemes\Http;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\Inventory\Services\Stock;
use Modules\TradeSchemes\Models\Budget;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Models\SchemeItem;
use Modules\TradeSchemes\Models\SchemeSlab;
use Modules\TradeSchemes\Services\Accruals;
use Modules\TradeSchemes\Services\SchemeBooks;
use Modules\TradeSchemes\Services\Schemes;

/** Schemes and budgets as the API shows them: names of tiers, territories, dealers, items and people; what was spent and what is left. */
class SchemesPresenter
{
    public function __construct(
        private DealerDirectory $directory,
        private Stock $stock,
        private Schemes $schemes,
        private Accruals $accruals,
        private SchemeBooks $books,
    ) {}

    /**
     * @param  Collection<int, Scheme>  $schemes
     * @return array<string, array<string, mixed>>
     */
    public function schemeLookups(Organization $company, Collection $schemes): array
    {
        $budgetIds = $schemes->pluck('budget_id')->filter()->unique()->values()->all();

        return [
            ...$this->directory->labels($company, $schemes->pluck('tier_id')->filter()->values()->all(), $schemes->pluck('territory_id')->filter()->values()->all()),
            'dealers' => $this->directory->names($company, $schemes->pluck('dealer_id')->filter()->values()->all()),
            'budgets' => $budgetIds === [] ? [] : $this->books->query(Budget::class, $company)->whereKey($budgetIds)->get()
                ->mapWithKeys(fn (Budget $budget) => [(string) $budget->getKey() => $budget->textIn('name')])->all(),
            'users' => $this->userNames($schemes->flatMap(fn (Scheme $scheme) => [$scheme->created_by, $scheme->submitted_by, $scheme->approved_by])->filter()->values()->all()),
            'spent' => $this->accruals->totals($company, 'scheme_id', $schemes->map(fn (Scheme $scheme) => (string) $scheme->getKey())->all()),
        ];
    }

    /** @param  array<string, array<string, mixed>>  $lookups */
    public function scheme(Scheme $scheme, array $lookups, ?User $viewer = null): array
    {
        $by = fn (?string $id) => $id === null ? null : ($lookups['users'][$id] ?? null);

        return [
            'id' => $scheme->getKey(), 'unit_id' => $scheme->unit_id, 'number' => $scheme->number, 'name' => $scheme->textIn('name'), 'names' => $scheme->texts('name'),
            'kind' => $scheme->kind, 'basis' => $scheme->basis, 'currency' => $scheme->currency, 'status' => $scheme->status, 'status_reason' => $scheme->status_reason,
            'tier_id' => $scheme->tier_id, 'tier_name' => $scheme->tier_id === null ? null : ($lookups['tiers'][$scheme->tier_id] ?? null),
            'territory_id' => $scheme->territory_id, 'territory_name' => $scheme->territory_id === null ? null : ($lookups['territories'][$scheme->territory_id] ?? null),
            'dealer_id' => $scheme->dealer_id, 'dealer_name' => $scheme->dealer_id === null ? null : ($lookups['dealers'][$scheme->dealer_id]['name'] ?? null),
            'for' => $scheme->dealer_id !== null ? 'dealer' : ($scheme->territory_id !== null || $scheme->tier_id !== null ? 'group' : 'all'),
            'budget_id' => $scheme->budget_id, 'budget_name' => $scheme->budget_id === null ? null : ($lookups['budgets'][$scheme->budget_id] ?? null),
            'starts_on' => $scheme->starts_on->toDateString(), 'ends_on' => $scheme->ends_on->toDateString(), 'note' => $scheme->note,
            'is_flash' => $scheme->is_flash, 'starts_at' => $scheme->starts_at?->toIso8601String(), 'ends_at' => $scheme->ends_at?->toIso8601String(),
            'total_cap_milli' => $scheme->total_cap_milli, 'dealer_cap_milli' => $scheme->dealer_cap_milli,
            'spent_minor' => $lookups['spent'][(string) $scheme->getKey()] ?? 0,
            'created_by' => $by($scheme->created_by), 'submitted_by' => $by($scheme->submitted_by),
            'approved_by' => $by($scheme->approved_by), 'approved_at' => $scheme->approved_at?->toIso8601String(),
            'version' => $scheme->version,
            'can' => $viewer === null ? null : $this->schemeCan($scheme, Organization::query()->find($scheme->unit_id), $viewer),
        ];
    }

    /** @return array<string, mixed> The scheme with its items, slabs and what it cost by kind. */
    public function fullScheme(Organization $company, Scheme $scheme, ?User $viewer): array
    {
        $items = $this->schemes->items($company, $scheme);
        $slabs = $this->schemes->slabs($company, $scheme);
        $names = collect($this->stock->items($company, [...$items->pluck('item_id')->filter()->all(), ...$slabs->pluck('free_item_id')->filter()->all()], null, 600))->keyBy('id');
        $categories = $items->pluck('category_id')->filter()->isEmpty() ? [] : $this->stock->categories($company);

        return [
            ...$this->scheme($scheme, $this->schemeLookups($company, collect([$scheme])), $viewer),
            'items' => $items->map(fn (SchemeItem $item) => [
                'item_id' => $item->item_id, 'sku' => $names[$item->item_id]['sku'] ?? null, 'item_name' => $names[$item->item_id]['name'] ?? null,
                'category_id' => $item->category_id, 'category_name' => $item->category_id === null ? null : ($categories[$item->category_id] ?? null),
                'min_quantity_milli' => $item->min_quantity_milli,
            ])->values()->all(),
            'slabs' => $slabs->map(fn (SchemeSlab $slab) => [
                'threshold' => $slab->threshold, 'discount_bp' => $slab->discount_bp, 'cash_back_bp' => $slab->cash_back_bp,
                'free_item_id' => $slab->free_item_id, 'free_item_name' => $slab->free_item_id === null ? null : ($names[$slab->free_item_id]['name'] ?? null),
                'free_quantity_milli' => $slab->free_quantity_milli, 'repeat' => $slab->repeat,
            ])->values()->all(),
            'spent_by_kind' => $this->accruals->byKind($company, 'scheme_id', (string) $scheme->getKey())->pluck('amount_minor', 'kind')->all(),
        ];
    }

    /**
     * @param  Collection<int, Budget>  $budgets
     * @return list<array<string, mixed>>
     */
    public function budgets(Organization $company, Collection $budgets, ?User $viewer = null): array
    {
        $labels = $this->directory->labels($company, [], $budgets->pluck('territory_id')->filter()->values()->all());
        $categories = $budgets->pluck('category_id')->filter()->isEmpty() ? [] : $this->stock->categories($company);
        $spent = $this->accruals->totals($company, 'budget_id', $budgets->map(fn (Budget $budget) => (string) $budget->getKey())->all());

        return $budgets->map(function (Budget $budget) use ($labels, $categories, $spent, $viewer) {
            $used = $spent[(string) $budget->getKey()] ?? 0;
            $unit = $viewer === null ? null : Organization::query()->find($budget->unit_id);
            $manage = $unit !== null && Gate::forUser($viewer)->allows('trade_schemes.budget', $unit) && $budget->status === 'active';

            return [
                'id' => $budget->getKey(), 'unit_id' => $budget->unit_id, 'name' => $budget->textIn('name'), 'names' => $budget->texts('name'),
                'territory_id' => $budget->territory_id, 'territory_name' => $budget->territory_id === null ? null : ($labels['territories'][$budget->territory_id] ?? null),
                'category_id' => $budget->category_id, 'category_name' => $budget->category_id === null ? null : ($categories[$budget->category_id] ?? null),
                'starts_on' => $budget->starts_on->toDateString(), 'ends_on' => $budget->ends_on->toDateString(),
                'currency' => $budget->currency, 'amount_minor' => $budget->amount_minor, 'spent_minor' => $used, 'left_minor' => $budget->amount_minor - $used,
                'used_bp' => $budget->amount_minor <= 0 ? 0 : intdiv($used * 10000, $budget->amount_minor),
                'status' => $budget->status, 'note' => $budget->note, 'version' => $budget->version,
                'can' => $viewer === null ? null : ['edit' => $manage, 'close' => $manage],
            ];
        })->values()->all();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function userNames(array $ids): array
    {
        return $ids === [] ? [] : User::query()->whereKey(array_values(array_unique($ids)))->pluck('name', 'id')->map(fn ($name) => (string) $name)->all();
    }

    /** @return array<string, bool> */
    private function schemeCan(Scheme $scheme, ?Organization $unit, User $viewer): array
    {
        $edit = $unit !== null && Gate::forUser($viewer)->allows('trade_schemes.edit', $unit);
        $approve = $unit !== null && Gate::forUser($viewer)->allows('trade_schemes.approve', $unit);
        $own = in_array($viewer->getKey(), [$scheme->created_by, $scheme->submitted_by], true);
        $open = in_array($scheme->status, ['draft', 'rejected'], true);

        return [
            'edit' => $edit && $open,
            'submit' => $edit && $open,
            'approve' => $approve && ! $own && $scheme->status === 'pending',
            'reject' => $approve && $scheme->status === 'pending',
            'end' => $scheme->status === 'active' ? $approve : ($edit && $open),
        ];
    }
}
