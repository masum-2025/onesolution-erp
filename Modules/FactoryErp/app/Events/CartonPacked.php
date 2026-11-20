<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.carton.packed: a carton was scanned as packed. Ids only.
 */
class CartonPacked
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $packingListId,
        public string $cartonId,
    ) {}

    public function name(): string
    {
        return 'factory_erp.carton.packed';
    }
}
