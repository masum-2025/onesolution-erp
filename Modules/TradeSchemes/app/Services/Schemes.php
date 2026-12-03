<?php

namespace Modules\TradeSchemes\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Services\Stock;
use Modules\TradeSchemes\Events\SchemeActivated;
use Modules\TradeSchemes\Events\SchemeEnded;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Models\Budget;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Models\SchemeItem;
use Modules\TradeSchemes\Models\SchemeSlab;

/**
 * Trade schemes. A scheme is for every dealer, a tier, a territory (and
 * everything below it), a tier in a territory, or one dealer; it counts the
 * items or categories named (none = every item) and gives, from the highest
 * slab reached: % off the dealer price (slab_discount), free goods
 * (free_goods), % paid back later (cash_back), or for a combo (every named
 * item, each its least quantity) % off or free goods. Made and changed as a
 * draft, sent for approval, approved by someone other than the one who made
 * or sent it; only then does it give. An active scheme is never changed: it
 * is ended and a new one made. Every step is in the audit log.
 */
class Schemes
{
    public const STEPS = ['submit', 'approve', 'reject', 'end'];

    private const FIELDS = ['kind', 'basis', 'tier_id', 'territory_id', 'dealer_id', 'budget_id', 'starts_on', 'ends_on', 'note'];

    public function __construct(
        private SchemeBooks $books,
        private Stock $stock,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  array{status?: ?string, kind?: ?string, dealer_id?: ?string, budget_id?: ?string, q?: ?string}  $filters
     * @return Builder<Scheme>
     */
    public function list(Organization $company, array $unitIds, array $filters): Builder
    {
        $term = trim((string) ($filters['q'] ?? ''));
        $like = '%'.addcslashes($term, '%_\\').'%';

        return $this->books->query(Scheme::class, $company)->whereIn('unit_id', $unitIds)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind))
            ->when($filters['dealer_id'] ?? null, fn ($query, $dealer) => $query->where('dealer_id', $dealer))
            ->when($filters['budget_id'] ?? null, fn ($query, $budget) => $query->where('budget_id', $budget))
            ->when($term !== '', fn ($query) => $query->where('number', 'like', $like))
            ->orderByDesc('starts_on')->orderByDesc('number');
    }

    /** @param  list<string>  $unitIds */
    public function find(Organization $company, array $unitIds, string $id): Scheme
    {
        return $this->books->query(Scheme::class, $company)->whereIn('unit_id', $unitIds)->whereKey($id)->first()
            ?? throw TradeSchemesException::notFound('scheme');
    }

    /** @return Collection<int, SchemeItem> */
    public function items(Organization $company, Scheme $scheme): Collection
    {
        return $this->books->query(SchemeItem::class, $company)->where('scheme_id', $scheme->getKey())->orderBy('id')->get();
    }

    /** @return Collection<int, SchemeSlab> */
    public function slabs(Organization $company, Scheme $scheme): Collection
    {
        return $this->books->query(SchemeSlab::class, $company)->where('scheme_id', $scheme->getKey())->orderBy('threshold')->get();
    }

    /** @param  array<string, mixed>  $data  Validated by SchemeRequest; tier, territory and dealer checked by the caller. */
    public function create(Organization $company, Organization $unit, array $data, User $actor): Scheme
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(Scheme::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }

        return $this->books->transaction($company, function () use ($company, $unit, $data, $actor) {
            $scheme = new Scheme([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(),
                'currency' => $this->books->currency($company), ...array_intersect_key($data, array_flip(self::FIELDS)),
            ]);
            $scheme->putTexts('name', $data['name']);
            $scheme->fill(['number' => $this->books->nextNumber($company, $unit), 'status' => 'draft', 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null]);
            $this->check($company, $unit, $scheme);
            $scheme->save();
            $this->putItems($company, $scheme, $data['items'] ?? []);
            $this->putSlabs($company, $unit, $scheme, $data['slabs'] ?? []);
            $this->audit->record('trade_schemes.scheme_created', $scheme, new: $this->values($company, $scheme), actor: $actor, organizationId: $company->getKey());

            return $scheme;
        });
    }

    /** A draft or sent-back scheme; sent back, it becomes a draft again. @param  array<string, mixed>  $data */
    public function update(Organization $company, Scheme $scheme, array $data, User $actor): Scheme
    {
        return $this->books->transaction($company, function () use ($company, $scheme, $data, $actor) {
            $scheme = $this->books->locked($company, $scheme, (int) $data['base_version'], ['draft', 'rejected']);
            $unit = $this->books->unit($scheme->unit_id);
            $old = $this->values($company, $scheme);
            $scheme->fill(array_intersect_key($data, array_flip(self::FIELDS)));
            if (($data['dealer_id'] ?? null) !== null) {
                $scheme->fill(['tier_id' => null, 'territory_id' => null]);
            } elseif (($data['tier_id'] ?? null) !== null || ($data['territory_id'] ?? null) !== null) {
                $scheme->dealer_id = null;
            }
            if (isset($data['name'])) {
                $scheme->putTexts('name', $data['name']);
            }
            $this->check($company, $unit, $scheme);
            $scheme->fill(['status' => 'draft', 'status_reason' => null]);
            $scheme->version++;
            $scheme->save();
            if (array_key_exists('items', $data)) {
                $this->putItems($company, $scheme, $data['items']);
            }
            if (array_key_exists('slabs', $data) || array_key_exists('kind', $data)) {
                $this->putSlabs($company, $unit, $scheme, $data['slabs'] ?? $this->slabs($company, $scheme)->map(fn (SchemeSlab $slab) => $slab->only(['threshold', 'discount_bp', 'cash_back_bp', 'free_item_id', 'free_quantity_milli', 'repeat']))->all());
            }
            $this->audit->record('trade_schemes.scheme_updated', $scheme, old: $old, new: $this->values($company, $scheme), actor: $actor, organizationId: $company->getKey());

            return $scheme;
        });
    }

    /** A step of the scheme's life; the caller has checked the permission for it. */
    public function step(Organization $company, Scheme $scheme, string $step, int $baseVersion, ?string $reason, User $actor): Scheme
    {
        if ($step === 'reject' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => __('trade_schemes::trade_schemes.validation.reason_needed')]);
        }
        $done = $this->books->transaction($company, function () use ($company, $scheme, $step, $baseVersion, $reason, $actor) {
            $from = ['submit' => ['draft', 'rejected'], 'approve' => ['pending'], 'reject' => ['pending'], 'end' => ['draft', 'rejected', 'active']][$step];
            $scheme = $this->books->locked($company, $scheme, $baseVersion, $from);
            $old = $this->values($company, $scheme);
            match ($step) {
                'submit' => $this->submit($company, $scheme, $actor),
                'approve' => $this->approve($company, $scheme, $actor),
                'reject' => $scheme->fill(['status' => 'rejected', 'status_reason' => $reason]),
                'end' => $scheme->fill(['status' => 'ended', 'status_reason' => $reason]),
            };
            $scheme->version++;
            $scheme->save();
            $this->audit->record("trade_schemes.scheme_{$step}", $scheme, old: $old, new: $this->values($company, $scheme), actor: $actor, organizationId: $company->getKey());

            return $scheme;
        });
        if ($step === 'approve') {
            SchemeActivated::dispatch((string) $company->getKey(), (string) $done->getKey());
        } elseif ($step === 'end') {
            SchemeEnded::dispatch((string) $company->getKey(), (string) $done->getKey());
        }

        return $done;
    }

    private function submit(Organization $company, Scheme $scheme, User $actor): void
    {
        if (! $this->books->query(SchemeSlab::class, $company)->where('scheme_id', $scheme->getKey())->exists()) {
            throw TradeSchemesException::noSlabs();
        }
        // The budget and the discount cap again: either may have changed since the draft was saved.
        $unit = $this->books->unit($scheme->unit_id);
        $this->check($company, $unit, $scheme);
        $this->checkCap($unit, $this->slabs($company, $scheme)->pluck('discount_bp')->filter()->all());
        $scheme->fill(['status' => 'pending', 'submitted_by' => $actor->getKey(), 'status_reason' => null]);
    }

    /** By someone other than the maker or the sender. */
    private function approve(Organization $company, Scheme $scheme, User $actor): void
    {
        if (in_array($actor->getKey(), [$scheme->created_by, $scheme->submitted_by], true)) {
            throw TradeSchemesException::ownApproval();
        }
        $this->check($company, $this->books->unit($scheme->unit_id), $scheme);
        $scheme->fill(['status' => 'active', 'approved_by' => $actor->getKey(), 'approved_at' => now(), 'status_reason' => null]);
    }

    /** Dates in order, and a budget that is open, in the same currency and covers the scheme's dates. */
    private function check(Organization $company, Organization $unit, Scheme $scheme): void
    {
        if ($scheme->ends_on !== null && $scheme->starts_on !== null && $scheme->ends_on->lessThan($scheme->starts_on)) {
            throw ValidationException::withMessages(['ends_on' => __('trade_schemes::trade_schemes.validation.ends_before_start')]);
        }
        if ($scheme->budget_id === null) {
            return;
        }
        $budget = $this->books->query(Budget::class, $company)->whereKey($scheme->budget_id)->whereIn('unit_id', $this->books->upwardIds($company, $unit))->first()
            ?? throw TradeSchemesException::notFound('budget');
        if ($budget->status !== 'active' || $budget->currency !== $scheme->currency) {
            throw TradeSchemesException::budgetClosed();
        }
        if ($scheme->starts_on->lessThan($budget->starts_on) || $scheme->ends_on->greaterThan($budget->ends_on)) {
            throw TradeSchemesException::outsideBudget($budget->starts_on->toDateString(), $budget->ends_on->toDateString());
        }
    }

    /**
     * The scheme's items replaced by these: known active items or categories; a combo names items, each with its least quantity.
     *
     * @param  list<array{item_id?: ?string, category_id?: ?string, min_quantity_milli?: ?int}>  $rows
     */
    private function putItems(Organization $company, Scheme $scheme, array $rows): void
    {
        $itemIds = array_values(array_unique(array_filter(array_column($rows, 'item_id'))));
        $known = $itemIds === [] ? [] : array_column($this->stock->items($company, $itemIds, null, count($itemIds)), 'id');
        $categories = array_filter(array_column($rows, 'category_id')) === [] ? [] : array_keys($this->stock->categories($company));
        foreach ($rows as $index => $row) {
            if (($row['item_id'] ?? null) !== null && ! in_array($row['item_id'], $known, true)) {
                throw ValidationException::withMessages(["items.{$index}.item_id" => __('trade_schemes::trade_schemes.validation.item_unknown')]);
            }
            if (($row['category_id'] ?? null) !== null && ! in_array($row['category_id'], array_map('strval', $categories), true)) {
                throw ValidationException::withMessages(["items.{$index}.category_id" => __('trade_schemes::trade_schemes.validation.category_unknown')]);
            }
            if ($scheme->kind === 'combo' && (($row['item_id'] ?? null) === null || (int) ($row['min_quantity_milli'] ?? 0) <= 0)) {
                throw ValidationException::withMessages(["items.{$index}.min_quantity_milli" => __('trade_schemes::trade_schemes.validation.combo_item')]);
            }
        }
        if ($scheme->kind === 'combo' && count($rows) < 2) {
            throw ValidationException::withMessages(['items' => __('trade_schemes::trade_schemes.validation.combo_two')]);
        }
        $this->books->query(SchemeItem::class, $company)->where('scheme_id', $scheme->getKey())->delete();
        foreach ($rows as $row) {
            (new SchemeItem([
                'organization_id' => $company->getKey(), 'scheme_id' => $scheme->getKey(), 'item_id' => $row['item_id'] ?? null,
                'category_id' => ($row['item_id'] ?? null) === null ? ($row['category_id'] ?? null) : null, 'min_quantity_milli' => (int) ($row['min_quantity_milli'] ?? 0),
            ]))->save();
        }
    }

    /**
     * The scheme's slabs replaced by these; each gives the reward its kind allows, % off within the discount cap.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function putSlabs(Organization $company, Organization $unit, Scheme $scheme, array $rows): void
    {
        $free = array_values(array_unique(array_filter(array_column($rows, 'free_item_id'))));
        $known = $free === [] ? [] : array_column($this->stock->items($company, $free, null, count($free)), 'id');
        foreach ($rows as $index => $row) {
            $discount = ($row['discount_bp'] ?? null) !== null;
            $cashBack = ($row['cash_back_bp'] ?? null) !== null;
            $goods = ($row['free_item_id'] ?? null) !== null;
            $fits = match ($scheme->kind) {
                'slab_discount' => $discount && ! $cashBack && ! $goods,
                'free_goods' => $goods && ! $discount && ! $cashBack,
                'cash_back' => $cashBack && ! $discount && ! $goods,
                'combo' => ($discount xor $goods) && ! $cashBack,
            };
            if (! $fits) {
                throw ValidationException::withMessages(["slabs.{$index}" => __("trade_schemes::trade_schemes.validation.reward_{$scheme->kind}")]);
            }
            if ($goods && (! in_array($row['free_item_id'], $known, true) || (int) ($row['free_quantity_milli'] ?? 0) <= 0)) {
                throw ValidationException::withMessages(["slabs.{$index}.free_item_id" => __('trade_schemes::trade_schemes.validation.free_item')]);
            }
        }
        $this->checkCap($unit, array_filter(array_column($rows, 'discount_bp')), 'slabs');
        $this->books->query(SchemeSlab::class, $company)->where('scheme_id', $scheme->getKey())->delete();
        foreach ($rows as $row) {
            $goods = ($row['free_item_id'] ?? null) !== null;
            (new SchemeSlab([
                'organization_id' => $company->getKey(), 'scheme_id' => $scheme->getKey(), 'threshold' => (int) $row['threshold'],
                'discount_bp' => $row['discount_bp'] ?? null, 'cash_back_bp' => $row['cash_back_bp'] ?? null,
                'free_item_id' => $goods ? $row['free_item_id'] : null, 'free_quantity_milli' => $goods ? (int) $row['free_quantity_milli'] : null,
                'repeat' => $goods && (bool) ($row['repeat'] ?? false),
            ]))->save();
        }
    }

    /** @param  array<int, int|null>  $discounts  basis points */
    private function checkCap(Organization $unit, array $discounts, string $field = 'slabs'): void
    {
        $cap = (int) $this->books->rule('max_discount_pct', $unit);
        if ($discounts !== [] && max($discounts) > $cap * 100) {
            throw ValidationException::withMessages([$field => __('trade_schemes::trade_schemes.validation.over_cap', ['pct' => $cap])]);
        }
    }

    /** @return array<string, mixed> What the audit log keeps of a scheme (with its items and slabs). */
    private function values(Organization $company, Scheme $scheme): array
    {
        return [
            'number' => $scheme->number, 'name' => $scheme->texts('name'), 'status' => $scheme->status, 'kind' => $scheme->kind, 'basis' => $scheme->basis,
            'currency' => $scheme->currency, 'tier_id' => $scheme->tier_id, 'territory_id' => $scheme->territory_id, 'dealer_id' => $scheme->dealer_id,
            'budget_id' => $scheme->budget_id, 'starts_on' => $scheme->starts_on?->toDateString(), 'ends_on' => $scheme->ends_on?->toDateString(),
            'items' => $this->items($company, $scheme)->map(fn (SchemeItem $item) => [$item->item_id, $item->category_id, $item->min_quantity_milli])->values()->all(),
            'slabs' => $this->slabs($company, $scheme)->map(fn (SchemeSlab $slab) => [$slab->threshold, $slab->discount_bp, $slab->cash_back_bp, $slab->free_item_id, $slab->free_quantity_milli, $slab->repeat])->values()->all(),
        ];
    }
}
