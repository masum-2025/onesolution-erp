<?php

namespace App\Platform\Studio\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** VB-6d: a no-code app was made into a code module (studio.app_promoted). Key, version and ids only. */
class AppPromoted
{
    use Dispatchable;

    public function __construct(public string $partnerId, public string $publicationId, public string $appKey, public int $appVersion) {}
}
