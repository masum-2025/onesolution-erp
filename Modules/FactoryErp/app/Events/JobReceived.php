<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pieces came back from a job-work vendor (good and rejects).
 * Manifest event "factory_erp.job.received". Ids and counts only.
 */
class JobReceived
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $jobOrderId,
        public string $orderId,
        public int $good,
        public int $rejects,
    ) {}

    public function name(): string
    {
        return 'factory_erp.job.received';
    }
}
