<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.inline.checked: a round of inline checks was written (green, yellow or red). Ids only.
 */
class InlineChecked
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $checkId,
        public string $lineId,
        public string $orderId,
        public string $colour,
    ) {}

    public function name(): string
    {
        return 'factory_erp.inline.checked';
    }
}
