<?php

namespace Modules\Library\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A copy was lent to a member. Ids only.
 */
class LoanIssued
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $loanId) {}
}
