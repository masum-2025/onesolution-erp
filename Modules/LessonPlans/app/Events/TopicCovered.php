<?php

namespace Modules\LessonPlans\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A topic was taught in a section (lesson_plans.topic_covered). Ids only.
 */
class TopicCovered
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $progressId, public string $sectionId, public string $subjectId) {}
}
