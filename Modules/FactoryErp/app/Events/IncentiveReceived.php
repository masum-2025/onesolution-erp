<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.incentive.received: a cash incentive claim was paid. Ids only.
 */
class IncentiveReceived
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $claimId,
    ) {}

    public function name(): string
    {
        return 'factory_erp.incentive.received';
    }
}
