<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * factory_erp.lc.amended: an amendment changed a master or BTB L/C's terms (approved, or applied at once). Ids and changed field names only.
 *
 * @param  list<string>  $fields
 */
class LcAmended
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $amendmentId,
        public string $lcKind,
        public string $lcId,
        public array $fields,
    ) {}

    public function name(): string
    {
        return 'factory_erp.lc.amended';
    }
}
