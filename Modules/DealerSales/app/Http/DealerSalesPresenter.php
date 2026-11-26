<?php

namespace Modules\DealerSales\Http;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Models\CreditRequest;
use Modules\DealerSales\Models\Deposit;
use Modules\DealerSales\Models\PriceList;
use Modules\DealerSales\Models\PriceListLine;
use Modules\DealerSales\Services\Deposits;
use Modules\DealerSales\Services\Pricing;
use Modules\DealerSales\Services\SalesBooks;
use Modules\Inventory\Services\Stock;

/** Dealer sales records as the API shows them; names looked up once per page. */
class DealerSalesPresenter
{
    public function __construct(
        private DealerDirectory $directory,
        private Stock $stock,
        private SalesBooks $books,
        private Pricing $pricing,
        private Deposits $deposits,
    ) {}

    /**
     * Names of the tiers, territories, dealers and people of these lists.
     *
     * @param  Collection<int, PriceList>  $lists
     * @return array<string, array<string, mixed>>
     */
    public function listLookups(Organization $company, Collection $lists): array
    {
        return [
            ...$this->directory->labels($company, $lists->pluck('tier_id')->filter()->values()->all(), $lists->pluck('territory_id')->filter()->values()->all()),
            'dealers' => $this->directory->names($company, $lists->pluck('dealer_id')->filter()->values()->all()),
            'users' => $this->userNames($lists->flatMap(fn (PriceList $list) => [$list->created_by, $list->submitted_by, $list->approved_by])->filter()->values()->all()),
        ];
    }

    /** @param  array<string, array<string, mixed>>  $lookups */
    public function priceList(PriceList $list, array $lookups, ?User $viewer = null): array
    {
        $unit = $viewer === null ? null : Organization::query()->find($list->unit_id);
        $by = fn (?string $id) => $id === null ? null : ($lookups['users'][$id] ?? null);

        return [
            'id' => $list->getKey(), 'unit_id' => $list->unit_id, 'number' => $list->number, 'name' => $list->textIn('name'), 'names' => $list->texts('name'),
            'currency' => $list->currency, 'status' => $list->status, 'status_reason' => $list->status_reason,
            'tier_id' => $list->tier_id, 'tier_name' => $list->tier_id === null ? null : ($lookups['tiers'][$list->tier_id] ?? null),
            'territory_id' => $list->territory_id, 'territory_name' => $list->territory_id === null ? null : ($lookups['territories'][$list->territory_id] ?? null),
            'dealer_id' => $list->dealer_id, 'dealer_name' => $list->dealer_id === null ? null : ($lookups['dealers'][$list->dealer_id]['name'] ?? null),
            'for' => $list->dealer_id !== null ? 'dealer' : ($list->territory_id !== null || $list->tier_id !== null ? 'group' : 'all'),
            'starts_on' => $list->starts_on->toDateString(), 'ends_on' => $list->ends_on?->toDateString(),
            'replaces_id' => $list->replaces_id, 'note' => $list->note,
            'created_by' => $by($list->created_by), 'submitted_by' => $by($list->submitted_by),
            'approved_by' => $by($list->approved_by), 'approved_at' => $list->approved_at?->toIso8601String(),
            'version' => $list->version,
            'can' => $viewer === null || $unit === null ? null : $this->listCan($list, $unit, $viewer),
        ];
    }

    /**
     * @param  Collection<int, PriceListLine>  $lines
     * @return list<array<string, mixed>>
     */
    public function lines(Organization $company, Collection $lines): array
    {
        $items = collect($this->stock->items($company, $lines->pluck('item_id')->all(), null, max(1, $lines->count())))->keyBy('id');

        return $lines->sortBy(fn (PriceListLine $line) => $items[$line->item_id]['sku'] ?? '~')->values()->map(fn (PriceListLine $line) => [
            'item_id' => $line->item_id, 'sku' => $items[$line->item_id]['sku'] ?? null, 'item_name' => $items[$line->item_id]['name'] ?? null,
            'list_price_minor' => $line->list_price_minor, 'dealer_price_minor' => $line->dealer_price_minor, 'retail_price_minor' => $line->retail_price_minor,
        ])->all();
    }

    /** @param  array<string, string>  $users */
    public function creditRequest(CreditRequest $request, array $users, array $dealers = []): array
    {
        return [
            'id' => $request->getKey(), 'dealer_id' => $request->dealer_id, 'dealer_name' => $dealers[$request->dealer_id]['name'] ?? null,
            'dealer_number' => $dealers[$request->dealer_id]['number'] ?? null, 'kind' => $request->kind, 'currency' => $request->currency,
            'old_limit_minor' => $request->old_limit_minor, 'new_limit_minor' => $request->new_limit_minor,
            'old_credit_days' => $request->old_credit_days, 'new_credit_days' => $request->new_credit_days,
            'reason' => $request->reason, 'status' => $request->status, 'decision_note' => $request->decision_note,
            'requested_by_id' => $request->requested_by, 'requested_by' => $users[$request->requested_by] ?? null,
            'decided_by' => $request->decided_by === null ? null : ($users[$request->decided_by] ?? null), 'decided_at' => $request->decided_at?->toIso8601String(),
            'created_at' => $request->created_at?->toIso8601String(), 'version' => $request->version,
        ];
    }

    /** @param  array<string, string>  $users  Leave empty for the portal (staff names stay out). */
    public function deposit(Deposit $entry, array $users = [], bool $reversed = false): array
    {
        return [
            'id' => $entry->getKey(), 'kind' => $entry->kind, 'amount_minor' => $entry->amount_minor, 'currency' => $entry->currency,
            'method' => $entry->method, 'reference' => $entry->reference, 'entry_on' => $entry->entry_on->toDateString(),
            'reverses_id' => $entry->reverses_id, 'is_reversed' => $reversed, 'note' => $entry->note,
            'recorded_by' => $users === [] ? null : ($users[$entry->recorded_by] ?? null),
        ];
    }

    /**
     * The dealer's prices with item names, by SKU.
     *
     * @param  array<string, mixed>  $dealer
     * @return list<array<string, mixed>>
     */
    public function dealerPrices(Organization $company, array $dealer, ?string $itemId = null, ?string $on = null): array
    {
        $prices = $this->pricing->forDealer($company, $dealer, $itemId === null ? null : [$itemId], $on === null ? null : CarbonImmutable::parse($on));
        $items = $prices === [] ? collect() : collect($this->stock->items($company, array_keys($prices), null, count($prices)))->keyBy('id');

        return collect($prices)->filter(fn ($price, $id) => $items->has($id))
            ->map(fn (array $price, string $id) => ['sku' => $items[$id]['sku'], 'item_name' => $items[$id]['name'], ...$price])
            ->sortBy('sku')->values()->all();
    }

    /** @return array<string, mixed> */
    public function depositData(Organization $company, string $dealerId, bool $staff): array
    {
        $entries = $this->deposits->of($company, $dealerId);
        $reversed = $entries->pluck('reverses_id')->filter()->flip();
        $users = $staff ? $this->userNames($entries->pluck('recorded_by')->all()) : [];

        return [
            'currency' => $this->books->currency($company),
            'balance_minor' => $this->deposits->balance($company, $dealerId),
            'entries' => $entries->map(fn (Deposit $entry) => $this->deposit($entry, $users, $reversed->has($entry->getKey())))->values(),
        ];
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
    private function listCan(PriceList $list, Organization $unit, User $viewer): array
    {
        $edit = Gate::forUser($viewer)->allows('dealer_sales.edit', $unit);
        $approve = Gate::forUser($viewer)->allows('dealer_sales.approve', $unit);
        $own = in_array($viewer->getKey(), [$list->created_by, $list->submitted_by], true);

        return [
            'edit' => $edit && in_array($list->status, ['draft', 'rejected'], true),
            'submit' => $edit && in_array($list->status, ['draft', 'rejected'], true),
            'approve' => $approve && ! $own && $list->status === 'pending',
            'reject' => $approve && $list->status === 'pending',
            'archive' => $list->status === 'active' ? $approve : ($edit && in_array($list->status, ['draft', 'rejected'], true)),
            'copy' => $edit && $list->status === 'active',
        ];
    }
}
