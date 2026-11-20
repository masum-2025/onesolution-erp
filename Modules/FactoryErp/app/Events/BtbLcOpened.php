<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.btb.opened: a back-to-back L/C was opened against a buyer's L/C. Ids only.
 */
class BtbLcOpened
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $btbLcId,
        public string $lcId,
    ) {}

    public function name(): string
    {
        return 'factory_erp.btb.opened';
    }
}
