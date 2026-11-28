<?php

namespace Modules\NoCode\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A company installed a no-code app (nocode.app_installed). Ids, key and version only. */
class AppInstalled
{
    use Dispatchable;

    public function __construct(public string $companyId, public string $installId, public string $appKey, public int $appVersion) {}
}
