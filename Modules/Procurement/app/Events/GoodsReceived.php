<?php

namespace Modules\Procurement\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Goods came in against a purchase order (put in stock by Inventory).
 * Manifest event "procurement.goods.received". Ids only.
 */
class GoodsReceived
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $orderId,
        public string $receiptId,
    ) {}

    public function name(): string
    {
        return 'procurement.goods.received';
    }
}
