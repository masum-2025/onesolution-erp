<?php

namespace Modules\DealerSales\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Goods left the depot for a dealer against an order (one delivery; the
 * order may still owe more). Manifest event "dealer_sales.order.delivered". Ids only.
 */
class PrimaryOrderDelivered
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $dealerId,
        public string $orderId,
        public string $deliveryId,
    ) {}

    public function name(): string
    {
        return 'dealer_sales.order.delivered';
    }
}
