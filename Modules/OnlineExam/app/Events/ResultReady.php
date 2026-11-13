<?php

namespace Modules\OnlineExam\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A try is fully marked: its score is ready. Ids only.
 */
class ResultReady
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $attemptId) {}
}
