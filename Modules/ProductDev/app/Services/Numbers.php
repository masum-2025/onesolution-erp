<?php

namespace Modules\ProductDev\Services;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\ProductDev\Models\Sequence;

/**
 * Numbers: the kind's prefix (rule product_dev.number_prefixes), the year
 * and a running number per kind and year ("SMP-2026-00001"). Taken inside the
 * caller's transaction, so a number is never used twice.
 */
class Numbers
{
    public function __construct(private Workshop $workshop) {}

    public function next(Organization $company, string $kind, CarbonImmutable $on): string
    {
        $year = (int) $on->format('Y');
        $sequence = $this->workshop->query(Sequence::class, $company)->where('kind', $kind)->where('year', $year)->lockForUpdate()->first();
        if ($sequence === null) {
            $sequence = new Sequence;
            $sequence->fill(['organization_id' => $company->getKey(), 'kind' => $kind, 'year' => $year, 'next' => 1]);
        }
        $number = $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        $prefixes = (array) $this->workshop->rule('number_prefixes', $company);
        $prefix = (string) ($prefixes[$kind] ?? strtoupper(substr($kind, 0, 3)));

        return sprintf('%s-%d-%05d', $prefix, $year, $number);
    }
}
