<?php

namespace Modules\DealerNetwork\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\DealerNetwork\Models\Sequence;

/**
 * Dealer numbers: the prefix (rule dealer_network.number_prefix), the year
 * and a running number per year ("DL-2026-00001"). Taken inside the
 * caller's transaction, so a number is never used twice.
 */
class Numbers
{
    public function __construct(private Network $network) {}

    public function next(Organization $company, Organization $unit): string
    {
        $year = (int) now()->format('Y');
        $sequence = $this->network->query(Sequence::class, $company)->where('kind', 'dealer')->where('year', $year)->lockForUpdate()->first();
        if ($sequence === null) {
            $sequence = new Sequence;
            $sequence->fill(['organization_id' => $company->getKey(), 'kind' => 'dealer', 'year' => $year, 'next' => 1]);
        }
        $number = $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        return sprintf('%s-%d-%05d', (string) $this->network->rule('number_prefix', $unit), $year, $number);
    }
}
