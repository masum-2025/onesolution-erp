<?php

namespace Modules\DealerSales\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A dealer's credit limit, credit days or hold changed (an approved credit
 * request). Manifest event "dealer_sales.credit.changed". Ids only.
 */
class DealerCreditChanged
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $dealerId,
        public string $requestId,
        public string $kind,
    ) {}

    public function name(): string
    {
        return 'dealer_sales.credit.changed';
    }
}
