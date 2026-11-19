<?php

namespace Modules\FactoryErp\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A line stood still: written when the downtime ends (or is written whole), with its minutes (maintenance may listen).
 * Manifest event "factory_erp.downtime.recorded". Ids and counts only.
 */
class DowntimeRecorded
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $downtimeId,
        public string $lineId,
        public string $reasonId,
        public int $minutes,
        public ?string $machineRef,
    ) {}

    public function name(): string
    {
        return 'factory_erp.downtime.recorded';
    }
}
