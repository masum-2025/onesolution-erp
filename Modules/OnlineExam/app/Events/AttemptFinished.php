<?php

namespace Modules\OnlineExam\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A try ended (by the student or by time) and was marked as far as it can be. Ids only.
 */
class AttemptFinished
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $attemptId) {}
}
