<?php

namespace Modules\ProductDev\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The buyer rejected a sample (one round); the next round may follow.
 * Manifest event "product_dev.sample.rejected". Ids only.
 */
class SampleRejected
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $sampleId,
        public string $styleId,
    ) {}

    public function name(): string
    {
        return 'product_dev.sample.rejected';
    }
}
