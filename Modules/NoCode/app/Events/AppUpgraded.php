<?php

namespace Modules\NoCode\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A company moved a no-code app to a newer approved version (nocode.app_upgraded). */
class AppUpgraded
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $installId, public string $appKey, public int $fromVersion, public int $toVersion) {}
}
