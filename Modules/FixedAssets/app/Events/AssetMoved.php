<?php

namespace Modules\FixedAssets\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An asset moved to another unit or room (fixed_assets.moved). Ids only.
 */
class AssetMoved
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $moveId) {}
}
