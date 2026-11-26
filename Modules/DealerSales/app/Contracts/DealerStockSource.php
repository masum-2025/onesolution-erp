<?php

namespace Modules\DealerSales\Contracts;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;

/**
 * What a dealer sold on (secondary sales) and holds now, per item, for the
 * suggested order. Field force (DL-6: dealer stock reports and secondary
 * orders) binds its own; until then NoDealerStock answers null and the
 * suggestion falls back to the dealer's own deliveries (basis "primary").
 */
interface DealerStockSource
{
    /**
     * @param  list<string>|null  $itemIds  null = every item
     * @return array{offtake: array<string, int>, stock: array<string, int>}|null Quantities in thousandths; null = not known.
     */
    public function forDealer(Organization $company, string $dealerId, ?array $itemIds, CarbonImmutable $from, CarbonImmutable $to): ?array;
}
