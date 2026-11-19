<?php

namespace Modules\ProductDev\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A style's cost sheet was approved (the earlier one superseded). Manifest
 * event "product_dev.cost_sheet.approved". Ids only.
 */
class CostSheetApproved
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $costSheetId,
        public string $styleId,
    ) {}

    public function name(): string
    {
        return 'product_dev.cost_sheet.approved';
    }
}
