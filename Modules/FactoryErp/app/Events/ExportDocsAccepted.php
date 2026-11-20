<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.export_docs.accepted: the bank accepted an export document set; the money is due on the day given. Ids and the date only.
 */
class ExportDocsAccepted
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $exportDocId,
        public string $lcId,
        public string $dueOn,
    ) {}

    public function name(): string
    {
        return 'factory_erp.export_docs.accepted';
    }
}
