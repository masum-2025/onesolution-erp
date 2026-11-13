<?php

namespace Modules\EducationLectures\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A teacher checked a student's answer (marks and comment, or do it again). Ids only.
 */
class HomeworkChecked
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $submissionId) {}
}
