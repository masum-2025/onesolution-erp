<?php

namespace Modules\TradeSchemes\Services;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\DealerSales\Contracts\SchemeSource;
use Modules\DealerSales\Services\Pricing;
use Modules\Inventory\Services\Stock;
use Modules\TradeSchemes\Models\Accrual;
use Modules\TradeSchemes\Models\Budget;
use Modules\TradeSchemes\Models\FlashClaim;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Models\SchemeItem;
use Modules\TradeSchemes\Models\SchemeSlab;

/**
 * What the active schemes give on a dealer order (Dealer sales asks through
 * its SchemeSource contract each time it prices an order).
 *
 * The schemes that run on the order day for the dealer (its unit and the
 * units above; every dealer, its tier, its territory or one above, or the
 * dealer itself) are measured on the order lines they count (by quantity or
 * by value at the dealer price); a combo needs every named item at its least
 * quantity. The highest slab reached gives its reward. Most generous first:
 * when rule trade_schemes.stack_schemes is off, an item already used by a
 * scheme is left to that one. Discounts on an item stop at rule
 * max_discount_pct of its dealer price. A scheme with a budget that cannot
 * pay for it gives nothing when rule budget_check says block, and gives
 * marked over budget when it says warn. With Trade schemes off at the
 * dealer's unit nothing is given. DL-5a-1: a flash offer is given only to a
 * dealer holding a claim on it, and only on the quantity still held.
 */
class SchemeEngine implements SchemeSource
{
    public function __construct(
        private SchemeBooks $books,
        private ModuleResolver $modules,
        private Stock $stock,
        private Pricing $pricing,
    ) {}

    public function apply(Organization $company, array $dealer, array $lines, CarbonImmutable $on): array
    {
        $none = ['lines' => [], 'free' => [], 'applied' => [], 'skipped' => []];
        $unit = $this->books->unit($dealer['unit_id']);
        if ($lines === [] || ! $this->modules->isEnabled('trade_schemes', $unit)) {
            return $none;
        }
        $schemes = $this->running($company, $unit, $dealer, $on->toDateString());
        // DL-5a-1: flash offers the dealer holds a claim on, whatever the order day (only on what is still held).
        $held = $this->held($company, $dealer['id']);
        if ($held !== []) {
            $schemes = $schemes->union($this->books->query(Scheme::class, $company)->whereKey(array_keys($held))->where('is_flash', true)->where('status', 'active')
                ->orderBy('number')->get()->keyBy(fn (Scheme $scheme) => (string) $scheme->getKey()));
        }
        if ($schemes->isEmpty()) {
            return $none;
        }
        $ids = $schemes->keys()->all();
        $items = $this->books->query(SchemeItem::class, $company)->whereIn('scheme_id', $ids)->get()->groupBy('scheme_id');
        $slabs = $this->books->query(SchemeSlab::class, $company)->whereIn('scheme_id', $ids)->orderByDesc('threshold')->get()->groupBy('scheme_id');
        $byItem = collect($lines)->keyBy('item_id');
        $categories = collect($this->stock->items($company, $byItem->keys()->all(), null, max(1, $byItem->count())))->pluck('category_id', 'id');
        $freePrices = $this->freePrices($company, $dealer, $slabs->flatten()->pluck('free_item_id')->filter()->unique()->values()->all(), $on);

        // Each scheme on its own: what it would give and cost.
        $offers = [];
        $skipped = [];
        foreach ($schemes as $id => $scheme) {
            $counted = $this->counted($scheme, $items[$id] ?? collect(), $byItem, $categories);
            if ($counted !== null && $scheme->is_flash) {
                $counted = self::capTo($counted, $held[$id] ?? 0);
            }
            $measure = $counted === null ? 0 : $this->measure($scheme, $counted);
            $slab = $counted === null ? null : ($slabs[$id] ?? collect())->first(fn (SchemeSlab $slab) => $slab->threshold <= $measure);
            if ($slab === null) {
                $next = ($slabs[$id] ?? collect())->sortBy('threshold')->first(fn (SchemeSlab $slab) => $slab->threshold > $measure);
                $skipped[] = [...$this->label($scheme), 'reason' => $counted === null ? 'combo_incomplete' : 'below_slab', 'measure' => $measure, 'next_threshold' => $next?->threshold];

                continue;
            }
            $offer = $this->offer($scheme, $slab, $counted, $measure, $freePrices);
            if ($scheme->is_flash) {
                // What the held quantity gets, spread over the whole line (the order prices a line at one unit price).
                foreach ($offer['per_unit'] as $itemId => $minor) {
                    $offer['per_unit'][$itemId] = intdiv($minor * $counted[$itemId]['quantity_milli'], max(1, $byItem[$itemId]['quantity_milli']));
                }
                $offer['per_unit'] = array_filter($offer['per_unit']);
            }
            $offers[] = $offer;
        }
        usort($offers, fn (array $a, array $b) => [$b['cost'], $a['scheme']->number] <=> [$a['cost'], $b['scheme']->number]);

        // Then together: stacking, the discount cap and the budgets.
        $stack = (bool) $this->books->rule('stack_schemes', $unit);
        $cap = (int) $this->books->rule('max_discount_pct', $unit);
        $budgetCheck = (string) $this->books->rule('budget_check', $unit);
        $capLeft = $byItem->map(fn (array $line) => intdiv($line['dealer_price_minor'] * $cap, 100))->all();
        $budgetLeft = $this->budgetsLeft($company, $schemes, $on->toDateString());
        $used = [];
        $result = $none;
        foreach ($offers as $offer) {
            $scheme = $offer['scheme'];
            if (! $stack && array_intersect($offer['touches'], $used) !== []) {
                $skipped[] = [...$this->label($scheme), 'reason' => 'not_stacked'];

                continue;
            }
            // The discount cap may make it give less than on its own.
            $give = [];
            $cost = 0;
            foreach ($offer['per_unit'] as $itemId => $minor) {
                if ($offer['kind'] === 'discount') {
                    $minor = min($minor, $capLeft[$itemId]);
                }
                if ($minor > 0) {
                    $give[$itemId] = $minor;
                    $cost += self::amount($byItem[$itemId]['quantity_milli'], $minor);
                }
            }
            $cost += $offer['free'] === null ? 0 : self::amount($offer['free']['quantity_milli'], $offer['free']['dealer_price_minor']);
            if ($give === [] && $offer['free'] === null) {
                $skipped[] = [...$this->label($scheme), 'reason' => 'over_cap'];

                continue;
            }
            $overBudget = false;
            if ($scheme->budget_id !== null && $budgetCheck !== 'off') {
                $left = $budgetLeft[$scheme->budget_id] ?? 0;
                if ($cost > $left) {
                    if ($budgetCheck === 'block') {
                        $skipped[] = [...$this->label($scheme), 'reason' => 'budget_used_up', 'budget_left_minor' => max(0, $left)];

                        continue;
                    }
                    $overBudget = true;
                }
            }
            if ($scheme->budget_id !== null) {
                $budgetLeft[$scheme->budget_id] = ($budgetLeft[$scheme->budget_id] ?? 0) - $cost;
            }
            foreach ($give as $itemId => $minor) {
                $result['lines'][$itemId][] = ['id' => (string) $scheme->getKey(), 'kind' => $offer['kind'], 'minor' => $minor];
                if ($offer['kind'] === 'discount') {
                    $capLeft[$itemId] -= $minor;
                }
            }
            if ($offer['free'] !== null) {
                $result['free'][] = [...$offer['free'], 'scheme_id' => (string) $scheme->getKey()];
            }
            $used = [...$used, ...$offer['touches']];
            $result['applied'][] = [...$this->label($scheme), 'kind' => $scheme->kind, 'cost_minor' => $cost, 'over_budget' => $overBudget];
        }
        $result['skipped'] = $skipped;

        return $result;
    }

    /** Price of a quantity (thousandths) at a unit price, rounded half up (as Dealer sales does). */
    public static function amount(int $quantityMilli, int $unitPriceMinor): int
    {
        return intdiv($quantityMilli * $unitPriceMinor + 500, 1000);
    }

    /**
     * Active schemes that run on the day for the dealer.
     *
     * @return Collection<string, Scheme>
     */
    public function running(Organization $company, Organization $unit, array $dealer, string $day): Collection
    {
        $path = array_values($dealer['territory_path'] ?? []);

        return $this->books->query(Scheme::class, $company)->where('status', 'active')->where('is_flash', false)->whereIn('unit_id', $this->books->upwardIds($company, $unit))
            ->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)
            ->where(fn ($query) => $query->where('dealer_id', $dealer['id'])->orWhere(fn ($open) => $open->whereNull('dealer_id')
                ->where(fn ($tier) => $tier->whereNull('tier_id')->orWhere('tier_id', $dealer['tier_id'] ?? '-'))
                ->where(fn ($territory) => $territory->whereNull('territory_id')->orWhereIn('territory_id', $path === [] ? ['-'] : $path))))
            ->orderBy('number')->get()->keyBy(fn (Scheme $scheme) => (string) $scheme->getKey());
    }

    /**
     * The order lines a scheme counts; null when a combo is not complete.
     *
     * @param  Collection<int, SchemeItem>  $items
     * @param  Collection<string, array<string, mixed>>  $lines
     * @param  Collection<string, ?string>  $categories
     * @return Collection<string, array<string, mixed>>|null
     */
    public function counted(Scheme $scheme, Collection $items, Collection $lines, Collection $categories): ?Collection
    {
        if ($scheme->kind === 'combo') {
            foreach ($items as $item) {
                if (($lines[$item->item_id]['quantity_milli'] ?? 0) < $item->min_quantity_milli) {
                    return null;
                }
            }

            return $lines->only($items->pluck('item_id')->all());
        }
        if ($items->isEmpty()) {
            return $lines;
        }
        $itemIds = $items->pluck('item_id')->filter()->all();
        $categoryIds = $items->pluck('category_id')->filter()->all();

        return $lines->filter(fn (array $line) => in_array($line['item_id'], $itemIds, true) || in_array($categories[$line['item_id']] ?? null, $categoryIds, true));
    }

    /**
     * DL-5a-1: the counted lines cut down to a held quantity, first lines first.
     *
     * @param  Collection<string, array<string, mixed>>  $counted
     * @return Collection<string, array<string, mixed>>
     */
    private static function capTo(Collection $counted, int $left): Collection
    {
        return $counted->map(function (array $line) use (&$left) {
            $quantity = min((int) $line['quantity_milli'], max(0, $left));
            $left -= $quantity;

            return [...$line, 'quantity_milli' => $quantity];
        })->filter(fn (array $line) => $line['quantity_milli'] > 0);
    }

    /**
     * DL-5a-1: what the dealer still holds of each flash offer (claims held and not yet used, in time).
     *
     * @return array<string, int> scheme id => milli
     */
    private function held(Organization $company, string $dealerId): array
    {
        $held = [];
        foreach ($this->books->query(FlashClaim::class, $company)->where('dealer_id', $dealerId)->where('status', 'held')->where('hold_until', '>', now())->get() as $claim) {
            $held[$claim->scheme_id] = ($held[$claim->scheme_id] ?? 0) + $claim->left();
        }

        return array_filter($held);
    }

    /** @param  Collection<string, array<string, mixed>>  $counted */
    private function measure(Scheme $scheme, Collection $counted): int
    {
        return $scheme->basis === 'quantity'
            ? (int) $counted->sum('quantity_milli')
            : (int) $counted->sum(fn (array $line) => self::amount($line['quantity_milli'], $line['dealer_price_minor']));
    }

    /**
     * What a scheme gives at a slab, before the cap and the budget.
     *
     * @param  Collection<string, array<string, mixed>>  $counted
     * @param  array<string, array{dealer_price_minor: int, list_price_minor: int}>  $freePrices
     * @return array{scheme: Scheme, kind: string, per_unit: array<string, int>, free: ?array<string, mixed>, touches: list<string>, cost: int}
     */
    private function offer(Scheme $scheme, SchemeSlab $slab, Collection $counted, int $measure, array $freePrices): array
    {
        $bp = $slab->discount_bp ?? $slab->cash_back_bp;
        $perUnit = $bp === null ? [] : $counted->map(fn (array $line) => intdiv($line['dealer_price_minor'] * $bp, 10000))->filter()->all();
        $free = null;
        if ($slab->free_item_id !== null) {
            $times = $slab->repeat && $slab->threshold > 0 ? intdiv($measure, $slab->threshold) : 1;
            $price = $freePrices[$slab->free_item_id] ?? ['dealer_price_minor' => 0, 'list_price_minor' => 0];
            $free = ['item_id' => $slab->free_item_id, 'quantity_milli' => $slab->free_quantity_milli * max(1, $times), ...$price];
        }
        $cost = array_sum(array_map(fn (string $itemId, int $minor) => self::amount($counted[$itemId]['quantity_milli'], $minor), array_keys($perUnit), $perUnit))
            + ($free === null ? 0 : self::amount($free['quantity_milli'], $free['dealer_price_minor']));

        return [
            'scheme' => $scheme, 'kind' => $slab->cash_back_bp !== null ? 'cash_back' : 'discount', 'per_unit' => $perUnit, 'free' => $free,
            'touches' => array_map('strval', $counted->keys()->all()), 'cost' => $cost,
        ];
    }

    /**
     * The dealer's price of the free items (what giving one costs); an item without a price costs nothing here.
     *
     * @param  list<string>  $itemIds
     * @return array<string, array{dealer_price_minor: int, list_price_minor: int}>
     */
    private function freePrices(Organization $company, array $dealer, array $itemIds, CarbonImmutable $on): array
    {
        if ($itemIds === []) {
            return [];
        }

        return collect($this->pricing->forDealer($company, $dealer, $itemIds, $on))
            ->map(fn (array $price) => ['dealer_price_minor' => (int) $price['net_price_minor'], 'list_price_minor' => (int) $price['list_price_minor']])->all();
    }

    /**
     * What each budget of these schemes still has: open on the day, its amount less what it has accrued; closed or out of its period = nothing.
     *
     * @param  Collection<string, Scheme>  $schemes
     * @return array<string, int>
     */
    private function budgetsLeft(Organization $company, Collection $schemes, string $day): array
    {
        $ids = $schemes->pluck('budget_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $spent = $this->books->query(Accrual::class, $company)->whereIn('budget_id', $ids)->groupBy('budget_id')
            ->selectRaw('budget_id, SUM(amount_minor) as spent')->pluck('spent', 'budget_id');

        return $this->books->query(Budget::class, $company)->whereKey($ids)->get()->mapWithKeys(fn (Budget $budget) => [
            (string) $budget->getKey() => $budget->status === 'active' && $budget->starts_on->toDateString() <= $day && $budget->ends_on->toDateString() >= $day
                ? $budget->amount_minor - (int) ($spent[$budget->getKey()] ?? 0) : 0,
        ])->all();
    }

    /** @return array{scheme_id: string, number: string, name: string} */
    private function label(Scheme $scheme): array
    {
        return ['scheme_id' => (string) $scheme->getKey(), 'number' => $scheme->number, 'name' => (string) $scheme->textIn('name')];
    }
}
