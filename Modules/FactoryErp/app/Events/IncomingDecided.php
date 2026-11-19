<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.incoming.decided: an incoming lot was decided (accept, reject, hold or use with deviation). Ids only;
 * Procurement may listen later (supplier returns of rejected lots).
 */
class IncomingDecided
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
        return 'factory_erp.incoming.decided';
    }
}
