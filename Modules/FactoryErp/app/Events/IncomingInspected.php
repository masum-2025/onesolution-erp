<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.incoming.inspected: an incoming lot was checked (pass or fail). Ids only;
 * Procurement may listen later (supplier returns of rejected lots).
 */
class IncomingInspected
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $inspectionId,
        public string $itemId,
        public ?string $receiptId,
        public string $result,
        public ?string $decision,
    ) {}

    public function name(): string
    {
        return 'factory_erp.incoming.inspected';
    }
}
