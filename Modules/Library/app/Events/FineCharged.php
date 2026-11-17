<?php

namespace Modules\Library\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A member owes a fine for a loan. Ids only.
 */
class FineCharged
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $fineId) {}
}
