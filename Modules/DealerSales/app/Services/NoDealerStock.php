<?php

namespace Modules\DealerSales\Services;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\DealerSales\Contracts\DealerStockSource;

/** No dealer stock or secondary sales known yet (Field force is not there to tell). */
class NoDealerStock implements DealerStockSource
{
    public function forDealer(Organization $company, string $dealerId, ?array $itemIds, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        return null;
    }
}
