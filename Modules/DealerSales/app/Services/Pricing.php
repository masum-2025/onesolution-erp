<?php

namespace Modules\DealerSales\Services;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\DealerSales\Models\PriceList;
use Modules\DealerSales\Models\PriceListLine;

/**
 * The price a dealer pays for an item today, and how it is made up (the
 * price waterfall): list (trade) price → trade discount → dealer price →
 * scheme discount (Trade schemes, later) → net price; and the dealer's
 * margin against the retail price (MRP).
 *
 * Of the active lists of the dealer's unit and the units above it that run
 * on the day, the most specific one that has the item wins: one made for the
 * dealer; then one for the dealer's territory or a territory above it
 * (nearest first; with the dealer's tier before without); then one for the
 * tier; then one for every dealer. Same place: the later start, then the
 * later approval. Used by orders (DL-2) through this class only.
 */
class Pricing
{
    public function __construct(private SalesBooks $books) {}

    /**
     * @param  array{id: string, unit_id: string, tier_id: string, territory_path: list<string>}  $dealer  From DealerDirectory.
     * @param  list<string>|null  $itemIds  null = every item priced for the dealer
     * @return array<string, array<string, mixed>> item id => price and waterfall
     */
    public function forDealer(Organization $company, array $dealer, ?array $itemIds = null, ?CarbonImmutable $on = null): array
    {
        $day = ($on ?? $this->books->today($company))->toDateString();
        $lists = $this->candidates($company, $dealer, $day);
        if ($lists->isEmpty()) {
            return [];
        }
        $lines = $this->books->query(PriceListLine::class, $company)->whereIn('price_list_id', $lists->keys()->all())
            ->when($itemIds !== null, fn ($query) => $query->whereIn('item_id', $itemIds))->get()->groupBy('item_id');
        $rank = $lists->keys()->flip();
        $prices = [];
        foreach ($lines as $itemId => $options) {
            /** @var PriceListLine $line */
            $line = $options->sortBy(fn (PriceListLine $line) => $rank[$line->price_list_id])->first();
            $prices[(string) $itemId] = $this->waterfall($line, $lists[$line->price_list_id]);
        }

        return $prices;
    }

    /** @return array<string, mixed> */
    public function waterfall(PriceListLine $line, PriceList $list): array
    {
        $listPrice = $line->list_price_minor;
        $dealerPrice = $line->dealer_price_minor;
        $scheme = 0;
        $net = $dealerPrice - $scheme;
        $retail = $line->retail_price_minor;

        return [
            'item_id' => (string) $line->item_id,
            'price_list_id' => (string) $list->getKey(),
            'price_list_number' => $list->number,
            'currency' => $list->currency,
            'list_price_minor' => $listPrice,
            'trade_discount_minor' => $listPrice - $dealerPrice,
            'trade_discount_bp' => self::share($listPrice - $dealerPrice, $listPrice),
            'dealer_price_minor' => $dealerPrice,
            'scheme_discount_minor' => $scheme,
            'net_price_minor' => $net,
            'retail_price_minor' => $retail,
            'margin_minor' => $retail === null ? null : $retail - $net,
            'margin_bp' => $retail === null ? null : self::share($retail - $net, $retail),
        ];
    }

    /** A part of a whole in basis points (1 % = 100), rounded down; 0 of nothing. */
    public static function share(int $part, int $whole): int
    {
        return $whole <= 0 ? 0 : intdiv($part * 10000, $whole);
    }

    /**
     * The lists that may price for the dealer on the day, most specific first.
     *
     * @return Collection<string, PriceList>
     */
    private function candidates(Organization $company, array $dealer, string $day): Collection
    {
        $path = array_values($dealer['territory_path']);
        $units = $this->books->upwardIds($company, $this->books->unit($dealer['unit_id']));

        return $this->books->query(PriceList::class, $company)->where('status', 'active')->whereIn('unit_id', $units)
            ->where('starts_on', '<=', $day)->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $day))
            ->where(fn ($query) => $query->where('dealer_id', $dealer['id'])->orWhere(fn ($open) => $open->whereNull('dealer_id')
                ->where(fn ($tier) => $tier->whereNull('tier_id')->orWhere('tier_id', $dealer['tier_id']))
                ->where(fn ($territory) => $territory->whereNull('territory_id')->orWhereIn('territory_id', $path === [] ? ['-'] : $path))))
            ->get()
            ->sortBy(fn (PriceList $list) => [
                $list->dealer_id !== null ? 0 : 1,
                $list->territory_id === null ? 99 : array_search($list->territory_id, $path, true),
                $list->tier_id !== null ? 0 : 1,
                -$list->starts_on->getTimestamp(),
                -($list->approved_at?->getTimestamp() ?? 0),
            ])
            ->keyBy(fn (PriceList $list) => (string) $list->getKey());
    }
}
