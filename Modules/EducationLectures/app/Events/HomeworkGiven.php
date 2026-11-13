<?php

namespace Modules\EducationLectures\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Homework was published to its section's students and guardians. Ids only.
 */
class HomeworkGiven
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $homeworkId) {}
}
