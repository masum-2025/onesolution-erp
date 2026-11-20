<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.packing.confirmed: a packing list was locked for shipping. Ids only.
 */
class PackingConfirmed
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $packingListId,
        public string $orderId,
    ) {}

    public function name(): string
    {
        return 'factory_erp.packing.confirmed';
    }
}
