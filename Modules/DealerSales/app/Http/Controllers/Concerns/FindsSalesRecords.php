<?php

namespace Modules\DealerSales\Http\Controllers\Concerns;

use App\Models\User;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Exceptions\DealerSalesException;
use Modules\DealerSales\Services\SalesBooks;

/**
 * The unit in the address (visible to the context), its company, and
 * dealers only of the unit and the units below it in the territories the
 * person looks after (Dealer network decides); anything else is the same 404.
 */
trait FindsSalesRecords
{
    use FindsVisibleOrganizations;

    /**
     * @return array{0: Organization, 1: Organization}
     */
    protected function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, app(SalesBooks::class)->companyOf($unit)];
    }

    /** @return list<string> */
    protected function unitIds(Organization $unit): array
    {
        return app(SalesBooks::class)->subtreeIds($unit);
    }

    /** @return array<string, mixed> */
    protected function dealerIn(Organization $unit, Organization $company, User $user, string $id): array
    {
        return app(DealerDirectory::class)->visible($unit, $company, $user, $id) ?? throw DealerSalesException::notFound('dealer');
    }

    /** A unit at or below the one in the address (default: that one), never a group. */
    protected function targetUnit(Organization $unit, ?string $id): Organization
    {
        if ($id === null || $id === $unit->getKey()) {
            app(SalesBooks::class)->companyOf($unit);

            return $unit;
        }
        if (! in_array($id, $this->unitIds($unit), true)) {
            throw DealerSalesException::notFound('unit');
        }

        return app(SalesBooks::class)->unit($id);
    }

    protected function unitOf(string $id): Organization
    {
        return app(SalesBooks::class)->unit($id);
    }
}
