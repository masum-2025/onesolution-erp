<?php

namespace Modules\DealerSales\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\DealerSales\Contracts\DealerStockSource;
use Modules\DealerSales\Models\Delivery;
use Modules\DealerSales\Models\DeliveryLine;
use Modules\DealerSales\Models\ReturnLine;
use Modules\DealerSales\Models\SalesReturn;
use Modules\Inventory\Services\Stock;

/**
 * What a dealer should order to hold rule dealer_sales.stock_norm_days of
 * stock: per item, what it sells in a day (over the last
 * dealer_sales.suggest_lookback_days) × the norm days, less what it holds,
 * rounded up to whole units. What it sells and holds come from a
 * DealerStockSource (Field force, DL-6: secondary sales and stock reports,
 * basis "secondary"); until one knows, from the dealer's own deliveries
 * less returns, its stock unknown (basis "primary").
 */
class SuggestedOrders
{
    public function __construct(
        private SalesBooks $books,
        private Pricing $pricing,
        private Stock $stock,
    ) {}

    /**
     * @param  array{id: string, unit_id: string, tier_id: string, territory_path: list<string>}  $dealer
     * @return array<string, mixed>
     */
    public function for(Organization $company, array $dealer): array
    {
        $unit = $this->books->unit($dealer['unit_id']);
        $norm = max(1, (int) $this->books->rule('stock_norm_days', $unit));
        $lookback = max(1, (int) $this->books->rule('suggest_lookback_days', $unit));
        $to = $this->books->today($company);
        $from = $to->subDays($lookback - 1);
        // Resolved on each call: the module that knows (Field force) may be turned on or bound later.
        $known = app(DealerStockSource::class)->forDealer($company, $dealer['id'], null, $from, $to);
        $offtake = $known['offtake'] ?? $this->delivered($company, $dealer['id'], $from->toDateString(), $to->toDateString());
        $stock = $known['stock'] ?? null;
        $itemIds = array_map('strval', array_keys(array_filter($offtake, fn (int $quantity) => $quantity > 0)));
        $prices = $itemIds === [] ? [] : $this->pricing->forDealer($company, $dealer, $itemIds, $to);
        $items = $itemIds === [] ? collect() : collect($this->stock->items($company, $itemIds, null, count($itemIds)))->keyBy('id');
        $currency = $this->books->currency($company);

        $lines = [];
        foreach ($itemIds as $itemId) {
            $target = (int) (ceil($offtake[$itemId] * $norm / $lookback / 1000) * 1000);
            $holds = $stock === null ? null : (int) ($stock[$itemId] ?? 0);
            $suggested = max(0, $target - ($holds ?? 0));
            if ($suggested === 0) {
                continue;
            }
            $price = ($prices[$itemId]['currency'] ?? null) === $currency ? $prices[$itemId]['net_price_minor'] : null;
            $lines[] = [
                'item_id' => $itemId, 'sku' => $items[$itemId]['sku'] ?? null, 'item_name' => $items[$itemId]['name'] ?? null,
                'offtake_milli' => $offtake[$itemId], 'daily_milli' => intdiv($offtake[$itemId], $lookback), 'stock_milli' => $holds,
                'target_milli' => $target, 'suggested_milli' => $suggested,
                'unit_price_minor' => $price, 'amount_minor' => $price === null ? null : Orders::amount($suggested, $price),
            ];
        }
        usort($lines, fn (array $a, array $b) => strcmp((string) $a['sku'], (string) $b['sku']));

        return [
            'basis' => $known === null ? 'primary' : 'secondary', 'stock_norm_days' => $norm, 'lookback_days' => $lookback,
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'currency' => $currency, 'lines' => $lines,
            'total_minor' => array_sum(array_map(fn (array $line) => (int) $line['amount_minor'], $lines)),
        ];
    }

    /** @return array<string, int> Delivered to the dealer per item in the days, less goods returned from those deliveries. */
    private function delivered(Organization $company, string $dealerId, string $from, string $to): array
    {
        $deliveries = $this->books->query(Delivery::class, $company)->where('dealer_id', $dealerId)->whereBetween('delivered_on', [$from, $to])->pluck('id')->all();
        if ($deliveries === []) {
            return [];
        }
        $out = $this->books->query(DeliveryLine::class, $company)->whereIn('delivery_id', $deliveries)->get(['item_id', 'quantity_milli'])
            ->groupBy('item_id')->map(fn ($rows) => (int) $rows->sum('quantity_milli'))->all();
        $returns = $this->books->query(SalesReturn::class, $company)->whereIn('delivery_id', $deliveries)->where('kind', 'return')->where('status', 'approved')->pluck('id')->all();
        if ($returns !== []) {
            foreach ($this->books->query(ReturnLine::class, $company)->whereIn('return_id', $returns)->get(['item_id', 'quantity_milli']) as $line) {
                $out[$line->item_id] = ($out[$line->item_id] ?? 0) - $line->quantity_milli;
            }
        }

        return $out;
    }
}
