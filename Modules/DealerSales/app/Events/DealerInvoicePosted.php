<?php

namespace Modules\DealerSales\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A delivery's invoice was written in Accounting (as a draft an accountant
 * posts). Manifest event "dealer_sales.invoice.posted". Ids only.
 */
class DealerInvoicePosted
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $dealerId,
        public string $deliveryId,
        public string $invoiceId,
    ) {}

    public function name(): string
    {
        return 'dealer_sales.invoice.posted';
    }
}
