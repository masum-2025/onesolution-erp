<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A bundle was scanned at a stage.
 * Manifest event "factory_erp.bundle.moved". Ids and counts only.
 */
class BundleMoved
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $bundleId,
        public string $orderId,
        public string $stageId,
        public int $good,
        public int $rejects,
    ) {}

    public function name(): string
    {
        return 'factory_erp.bundle.moved';
    }
}
