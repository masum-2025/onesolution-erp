<?php

namespace Modules\Education\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * EDU-3a: an application moved on (test, waiting, offered, admitted,
 * rejected, withdrawn). The applicant of an online round is told by SMS.
 * Ids only.
 */
class AdmissionDecided
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $admissionId, public string $status) {}
}
