<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pieces of an order finished a stage (wash, print, assemble …).
 * Manifest event "factory_erp.stage.moved". Ids and counts only.
 */
class StageMoved
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $orderId,
        public string $stageId,
        public string $stageCode,
        public int $good,
        public int $rejects,
    ) {}

    public function name(): string
    {
        return 'factory_erp.stage.moved';
    }
}
