<?php

namespace Modules\DealerSales\Contracts;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;

/**
 * What trade schemes give on a dealer order. Dealer sales asks; Trade
 * schemes (DL-4) binds its own engine, and with it off nothing is given
 * (NoSchemes). Asked each time an order is priced (draft and sent).
 */
interface SchemeSource
{
    /**
     * @param  array{id: string, unit_id: string, tier_id: ?string, territory_path: list<string>}  $dealer  From DealerDirectory.
     * @param  list<array{item_id: string, quantity_milli: int, dealer_price_minor: int, list_price_minor: int}>  $lines  Paid lines at the dealer's price.
     * @return array{
     *     lines: array<string, list<array{id: string, kind: string, minor: int}>>,
     *     free: list<array{item_id: string, quantity_milli: int, dealer_price_minor: int, list_price_minor: int, scheme_id: string}>,
     *     applied: list<array<string, mixed>>,
     *     skipped: list<array<string, mixed>>
     * }  lines: per item what each scheme gives per unit (kind discount = off the price, cash_back = paid later);
     *    free: goods given free; applied / skipped: the schemes, for the order to show.
     */
    public function apply(Organization $company, array $dealer, array $lines, CarbonImmutable $on): array;
}
