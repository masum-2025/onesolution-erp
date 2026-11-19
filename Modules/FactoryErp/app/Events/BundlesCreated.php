<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A lay was split into bundles (first time, or again with another size).
 * Manifest event "factory_erp.bundles.created". Ids and counts only.
 */
class BundlesCreated
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $cuttingId,
        public string $orderId,
        public int $bundles,
    ) {}

    public function name(): string
    {
        return 'factory_erp.bundles.created';
    }
}
