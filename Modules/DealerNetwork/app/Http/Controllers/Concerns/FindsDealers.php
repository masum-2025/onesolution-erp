<?php

namespace Modules\DealerNetwork\Http\Controllers\Concerns;

use App\Models\User;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Modules\DealerNetwork\Exceptions\DealerNetworkException;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Services\Coverage;
use Modules\DealerNetwork\Services\Network;

/**
 * The unit in the address (visible to the context), its company, and
 * dealers only of the unit and the units below it, in the territories the
 * person looks after (all of them with view_all); anything else is the
 * same 404.
 */
trait FindsDealers
{
    use FindsVisibleOrganizations;

    /**
     * @return array{0: Organization, 1: Organization}
     */
    protected function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, app(Network::class)->companyOf($unit)];
    }

    /** @return list<string> */
    protected function unitIds(Organization $unit): array
    {
        return app(Network::class)->subtreeIds($unit);
    }

    protected function dealerIn(Organization $unit, Organization $company, User $user, string $id): Dealer
    {
        $dealer = app(Network::class)->query(Dealer::class, $company)->whereKey($id)->first();
        $territories = app(Coverage::class)->visibleTerritories($unit, $company, $user);
        if ($dealer === null || ! in_array($dealer->unit_id, $this->unitIds($unit), true)
            || ($territories !== null && ! in_array($dealer->territory_id, $territories, true))) {
            throw DealerNetworkException::notFound('dealer');
        }

        return $dealer;
    }

    /** A unit at or below the one in the address (default: that one), never a group. */
    protected function targetUnit(Organization $unit, ?string $id): Organization
    {
        if ($id === null || $id === $unit->getKey()) {
            app(Network::class)->companyOf($unit);

            return $unit;
        }
        if (! in_array($id, $this->unitIds($unit), true)) {
            throw DealerNetworkException::notFound('unit');
        }

        return app(Network::class)->unit($id);
    }

    protected function unitOf(string $id): Organization
    {
        return app(Network::class)->unit($id);
    }
}
