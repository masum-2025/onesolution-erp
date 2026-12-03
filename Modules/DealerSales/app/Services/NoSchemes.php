<?php

namespace Modules\DealerSales\Services;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\DealerSales\Contracts\SchemeSource;

/** Without Trade schemes: no scheme gives anything. */
class NoSchemes implements SchemeSource
{
    public function apply(Organization $company, array $dealer, array $lines, CarbonImmutable $on): array
    {
        return ['lines' => [], 'free' => [], 'applied' => [], 'skipped' => []];
    }
}
