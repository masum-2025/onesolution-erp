<?php

namespace Modules\FixedAssets\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An asset came back from a person (fixed_assets.returned). Ids only.
 */
class AssetReturned
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $assignmentId) {}
}
