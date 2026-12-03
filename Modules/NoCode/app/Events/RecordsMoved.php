<?php

namespace Modules\NoCode\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** VB-6d-2: a company's records of a promoted app were moved into its code module (nocode.records_moved). Ids, key and counts only. */
class RecordsMoved
{
    use Dispatchable;

    /** @param  array<string, int>  $counts */
    public function __construct(public string $companyId, public string $appKey, public int $appVersion, public array $counts) {}
}
