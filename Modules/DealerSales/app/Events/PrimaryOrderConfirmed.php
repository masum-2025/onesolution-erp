<?php

namespace Modules\DealerSales\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A dealer's order was confirmed (at once, or approved over the credit
 * limit): the depot may deliver. Manifest event "dealer_sales.order.confirmed". Ids only.
 */
class PrimaryOrderConfirmed
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $dealerId,
        public string $orderId,
    ) {}

    public function name(): string
    {
        return 'dealer_sales.order.confirmed';
    }
}
