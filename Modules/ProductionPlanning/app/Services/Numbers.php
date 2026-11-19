<?php

namespace Modules\ProductionPlanning\Services;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\ProductionPlanning\Models\Sequence;

/**
 * Plan numbers: the prefix (rule production_planning.number_prefix), the
 * year and a running number per year ("PP-2026-00001"). Taken inside the
 * caller's transaction, so a number is never used twice.
 */
class Numbers
{
    public function __construct(private Planner $planner) {}

    public function next(Organization $company, CarbonImmutable $on): string
    {
        $year = (int) $on->format('Y');
        $sequence = $this->planner->query(Sequence::class, $company)->where('kind', 'plan')->where('year', $year)->lockForUpdate()->first();
        if ($sequence === null) {
            $sequence = new Sequence;
            $sequence->fill(['organization_id' => $company->getKey(), 'kind' => 'plan', 'year' => $year, 'next' => 1]);
        }
        $number = $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        return sprintf('%s-%d-%05d', (string) $this->planner->rule('number_prefix', $company), $year, $number);
    }
}
