<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A lay was cut for an order (pieces now on the cutting table).
 * Manifest event "factory_erp.lay.cut". Ids and counts only.
 */
class LayCut
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $cuttingId,
        public string $orderId,
        public int $pieces,
    ) {}

    public function name(): string
    {
        return 'factory_erp.lay.cut';
    }
}
