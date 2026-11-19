<?php

namespace Modules\ProductDev\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The buyer approved a sample (one round). Manifest event
 * "product_dev.sample.approved". Ids only.
 */
class SampleApproved
{
    use Dispatchable;

    public function __construct(
        public string $companyId,
        public string $sampleId,
        public string $styleId,
    ) {}

    public function name(): string
    {
        return 'product_dev.sample.approved';
    }
}
