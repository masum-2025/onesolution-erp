<?php

namespace Modules\DealerSales\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\DealerSales\Models\Sequence;

/**
 * Running numbers of price lists, orders, deliveries and returns: the
 * kind's prefix (rule dealer_sales.{kind}_prefix), the year and a running
 * number per kind and year ("PL-2026-0001", "ORD-2026-0001"). Taken inside
 * the caller's transaction, so a number is never used twice.
 */
class Numbers
{
    public const KINDS = ['price_list', 'order', 'delivery', 'return', 'collection'];

    public function __construct(private SalesBooks $books) {}

    public function next(Organization $company, Organization $unit, string $kind = 'price_list'): string
    {
        $year = (int) $this->books->today($company)->format('Y');
        $sequence = $this->books->query(Sequence::class, $company)->where('kind', $kind)->where('year', $year)->lockForUpdate()->first();
        if ($sequence === null) {
            $sequence = new Sequence;
            $sequence->fill(['organization_id' => $company->getKey(), 'kind' => $kind, 'year' => $year, 'next' => 1]);
        }
        $number = (int) $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        return sprintf('%s-%d-%04d', (string) $this->books->rule("{$kind}_prefix", $unit), $year, $number);
    }
}
