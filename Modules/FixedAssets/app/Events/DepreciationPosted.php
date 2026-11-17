<?php

namespace Modules\FixedAssets\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A month of depreciation was posted (fixed_assets.depreciation_posted). Ids only.
 */
class DepreciationPosted
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $runId) {}
}
