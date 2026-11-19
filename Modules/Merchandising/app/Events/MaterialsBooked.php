<?php

namespace Modules\Merchandising\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An order's materials were asked for as a requisition (Procurement). Manifest event
 * "merchandising.materials.booked". Ids only.
 */
class MaterialsBooked
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $factoryOrderId,
        public string $requisitionId,
    ) {}

    public function name(): string
    {
        return 'merchandising.materials.booked';
    }
}
