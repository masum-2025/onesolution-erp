<?php

namespace Modules\ProductionPlanning\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A plan was cancelled (its line's days are free again).
 * Manifest event "production_planning.plan.cancelled". Ids only.
 */
class PlanCancelled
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
        return 'production_planning.plan.cancelled';
    }
}
