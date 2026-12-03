<?php

namespace Modules\DealerSales\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** Money from a dealer was cleared (cash, wallet or bank deposit at once; a cheque when it clears). Manifest event "dealer_sales.collection.received". Ids and the amount only. */
class CollectionReceived
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $dealerId,
        public string $collectionId,
        public int $amountMinor,
    ) {}

    public function name(): string
    {
        return 'dealer_sales.collection.received';
    }
}
