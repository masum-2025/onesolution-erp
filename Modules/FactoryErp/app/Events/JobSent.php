<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pieces of an order went out to a job-work vendor.
 * Manifest event "factory_erp.job.sent". Ids and counts only.
 */
class JobSent
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $jobOrderId,
        public string $orderId,
        public int $pieces,
    ) {}

    public function name(): string
    {
        return 'factory_erp.job.sent';
    }
}
