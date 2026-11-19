<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A job order became the vendor draft bill in Accounting.
 * Manifest event "factory_erp.job.billed". Ids and counts only.
 */
class JobBilled
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $jobOrderId,
        public string $billId,
        public int $amountMinor,
    ) {}

    public function name(): string
    {
        return 'factory_erp.job.billed';
    }
}
