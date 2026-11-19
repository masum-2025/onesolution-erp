<?php

namespace Modules\Procurement\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A requisition was approved (by a person, or at once with rule
 * procurement.requisition_approval off). Manifest event
 * "procurement.requisition.approved". Ids only; the source names the module
 * record that raised it (merchandising: an order), if any.
 */
class RequisitionApproved
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $requisitionId,
        public ?string $sourceModule = null,
        public ?string $sourceType = null,
        public ?string $sourceId = null,
    ) {}

    public function name(): string
    {
        return 'procurement.requisition.approved';
    }
}
