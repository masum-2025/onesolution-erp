<?php

namespace Modules\Timetable\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A section's routine became visible to its students and guardians. Ids only.
 */
class TimetablePublished
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $timetableId) {}
}
