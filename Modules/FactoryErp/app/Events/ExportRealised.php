<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.export.realised: the bank paid (part of) an export document set; complete when the set is now realised. Ids only.
 */
class ExportRealised
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $realisationId,
        public string $exportDocId,
        public string $lcId,
        public bool $complete,
    ) {}

    public function name(): string
    {
        return 'factory_erp.export.realised';
    }
}
