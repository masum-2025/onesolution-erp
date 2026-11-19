<?php

namespace Modules\ProductionPlanning\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A plan was made firm (the order will be made on that line from that day).
 * Manifest event "production_planning.plan.firmed". Ids only.
 */
class PlanFirmed
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $planId,
        public string $orderId,
        public string $lineId,
    ) {}

    public function name(): string
    {
        return 'production_planning.plan.firmed';
    }
}
