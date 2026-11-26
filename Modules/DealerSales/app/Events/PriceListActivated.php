<?php

namespace Modules\DealerSales\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A dealer price list was approved and is now in use (an older one it
 * replaces is archived). Manifest event "dealer_sales.price_list.activated". Ids only.
 */
class PriceListActivated
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $priceListId,
        public ?string $replacedId,
    ) {}

    public function name(): string
    {
        return 'dealer_sales.price_list.activated';
    }
}
