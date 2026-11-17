<?php

namespace Modules\Library\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A loan ended: the copy came back, or was lost. Ids only.
 */
class LoanReturned
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $loanId) {}
}
