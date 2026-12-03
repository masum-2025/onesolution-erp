<?php

namespace Modules\DealerSales\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A dealer's cheque bounced: its receipts were voided. Manifest event "dealer_sales.collection.bounced". Ids and the amount only. */
class CollectionBounced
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
        return 'dealer_sales.collection.bounced';
    }
}
