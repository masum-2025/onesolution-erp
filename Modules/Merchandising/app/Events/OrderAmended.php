<?php

namespace Modules\Merchandising\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A buyer's change was applied to a factory order (planning and cutting may follow it). Manifest event
 * "merchandising.order.amended". Ids only.
 */
class OrderAmended
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $amendmentId,
        public string $factoryOrderId,
    ) {}

    public function name(): string
    {
        return 'merchandising.order.amended';
    }
}
