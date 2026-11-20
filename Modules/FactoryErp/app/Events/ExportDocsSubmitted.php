<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.export_docs.submitted: an export document set was presented to the bank. Ids only.
 */
class ExportDocsSubmitted
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $exportDocId,
        public string $lcId,
    ) {}

    public function name(): string
    {
        return 'factory_erp.export_docs.submitted';
    }
}
