<?php

namespace Modules\DealerSales\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A dealer's health score fell below the warning rule (and, when held, below
 * the auto-hold rule too). Manifest event "dealer_sales.health.warning". Ids and the score only.
 */
class DealerHealthWarning
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $dealerId,
        public string $scoreId,
        public int $score,
        public bool $held,
    ) {}

    public function name(): string
    {
        return 'dealer_sales.health.warning';
    }
}
