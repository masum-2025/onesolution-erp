<?php

namespace Modules\OnlineExam\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A test was published to its sections' students and guardians. Ids only.
 */
class TestPublished
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $testId) {}
}
