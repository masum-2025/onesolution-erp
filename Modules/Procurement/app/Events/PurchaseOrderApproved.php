<?php

namespace Modules\Procurement\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A purchase order was approved (within the limit, or by someone else).
 * Manifest event "procurement.order.approved". Ids only.
 */
class PurchaseOrderApproved
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $orderId,
    ) {}

    public function name(): string
    {
        return 'procurement.order.approved';
    }
}
