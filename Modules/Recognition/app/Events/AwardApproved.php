<?php

namespace Modules\Recognition\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An award was approved (recognition.award_approved): at once when given
 * without cash above the approval amount, else when a second person
 * approved it. Payroll (or anything else) may pay its cash from here. Ids only.
 */
class AwardApproved
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $awardId) {}
}
