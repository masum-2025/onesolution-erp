<?php

namespace Modules\FixedAssets\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An asset was handed to a person (fixed_assets.assigned). Ids only.
 */
class AssetAssigned
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $assignmentId) {}
}
