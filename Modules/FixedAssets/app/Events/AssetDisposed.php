<?php

namespace Modules\FixedAssets\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An asset was sold, scrapped, donated or written off (fixed_assets.disposed). Ids only.
 */
class AssetDisposed
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $disposalId) {}
}
