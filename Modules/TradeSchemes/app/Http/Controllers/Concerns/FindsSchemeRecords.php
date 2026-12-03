<?php

namespace Modules\TradeSchemes\Http\Controllers\Concerns;

use App\Models\User;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Services\SchemeBooks;

/**
 * The unit in the address (visible to the context), its company, records of
 * the unit and the units below it, and dealers only in the territories the
 * person looks after (Dealer network decides); anything else is the same 404.
 */
trait FindsSchemeRecords
{
    use FindsVisibleOrganizations;

    /** @return array{0: Organization, 1: Organization} */
    protected function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, app(SchemeBooks::class)->companyOf($unit)];
    }

    /** @return list<string> */
    protected function unitIds(Organization $unit): array
    {
        return app(SchemeBooks::class)->subtreeIds($unit);
    }

    /** @return array<string, mixed> */
    protected function dealerIn(Organization $unit, Organization $company, User $user, string $id): array
    {
        return app(DealerDirectory::class)->visible($unit, $company, $user, $id) ?? throw TradeSchemesException::notFound('dealer');
    }

    /** A unit at or below the one in the address (default: that one), never a group. */
    protected function targetUnit(Organization $unit, ?string $id): Organization
    {
        if ($id === null || $id === $unit->getKey()) {
            app(SchemeBooks::class)->companyOf($unit);

            return $unit;
        }
        if (! in_array($id, $this->unitIds($unit), true)) {
            throw TradeSchemesException::notFound('unit');
        }

        return app(SchemeBooks::class)->unit($id);
    }

    protected function unitOf(string $id): Organization
    {
        return app(SchemeBooks::class)->unit($id);
    }
}
