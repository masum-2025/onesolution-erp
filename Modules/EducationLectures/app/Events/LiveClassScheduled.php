<?php

namespace Modules\EducationLectures\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A live class was scheduled for a section. Ids only.
 */
class LiveClassScheduled
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $liveClassId) {}
}
