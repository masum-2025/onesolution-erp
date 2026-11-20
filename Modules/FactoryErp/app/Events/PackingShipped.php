<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.packing.shipped: a packing list left with its shipment. Ids only.
 */
class PackingShipped
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $packingListId,
        public string $shipmentId,
    ) {}

    public function name(): string
    {
        return 'factory_erp.packing.shipped';
    }
}
