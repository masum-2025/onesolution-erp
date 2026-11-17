<?php

namespace Modules\FixedAssets\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An asset was registered (event fixed_assets.acquired). Ids only.
 */
class AssetAcquired
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $assetId) {}
}
