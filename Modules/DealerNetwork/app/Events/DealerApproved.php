<?php

namespace Modules\DealerNetwork\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A dealer was approved and may now trade (orders, credit, schemes).
 * Manifest event "dealer_network.dealer.approved". Ids only.
 */
class DealerApproved
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $dealerId,
        public string $tierId,
        public string $territoryId,
    ) {}

    public function name(): string
    {
        return 'dealer_network.dealer.approved';
    }
}
