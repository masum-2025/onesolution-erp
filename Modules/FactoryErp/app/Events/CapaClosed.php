<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.capa.closed: a corrective action was closed. Ids only.
 */
class CapaClosed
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
        return 'factory_erp.capa.closed';
    }
}
