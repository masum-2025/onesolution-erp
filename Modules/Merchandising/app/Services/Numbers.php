<?php

namespace Modules\Merchandising\Services;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\Merchandising\Models\Sequence;

/**
 * Numbers: the kind's prefix (rule merchandising.number_prefixes), the year
 * and a running number per kind and year ("QT-2026-00001"). Taken inside the
 * caller's transaction, so a number is never used twice.
 */
class Numbers
{
    public function __construct(private Merchandise $merchandise) {}

    public function next(Organization $company, string $kind, CarbonImmutable $on): string
    {
        $year = (int) $on->format('Y');
        $sequence = $this->merchandise->query(Sequence::class, $company)->where('kind', $kind)->where('year', $year)->lockForUpdate()->first();
        if ($sequence === null) {
            $sequence = new Sequence;
            $sequence->fill(['organization_id' => $company->getKey(), 'kind' => $kind, 'year' => $year, 'next' => 1]);
        }
        $number = $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        $prefixes = (array) $this->merchandise->rule('number_prefixes', $company);
        $prefix = (string) ($prefixes[$kind] ?? strtoupper(substr($kind, 0, 3)));

        return sprintf('%s-%d-%05d', $prefix, $year, $number);
    }
}
