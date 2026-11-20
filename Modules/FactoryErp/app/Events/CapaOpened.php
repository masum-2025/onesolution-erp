<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.capa.opened: a corrective action was opened. Ids only.
 */
class CapaOpened
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $capaId,
        public string $sourceKind,
        public ?string $sourceId,
    ) {}

    public function name(): string
    {
        return 'factory_erp.capa.opened';
    }
}
