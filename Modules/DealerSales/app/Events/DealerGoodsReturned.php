<?php

namespace Modules\DealerSales\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** Goods a dealer sent back or claimed as damaged were approved (DL-4a-2). Manifest event "dealer_sales.goods.returned". Ids only. */
class DealerGoodsReturned
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $dealerId,
        public string $returnId,
    ) {}

    public function name(): string
    {
        return 'dealer_sales.goods.returned';
    }
}
