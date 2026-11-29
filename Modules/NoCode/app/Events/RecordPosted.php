<?php

namespace Modules\NoCode\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A no-code record went into the books, or back out (nocode.record_posted, VB-5d-1). */
class RecordPosted
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $appKey, public string $entity, public string $recordId, public string $journalId, public bool $reversed) {}
}
