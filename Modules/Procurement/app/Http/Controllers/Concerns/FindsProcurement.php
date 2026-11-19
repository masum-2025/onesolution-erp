<?php

namespace Modules\Procurement\Http\Controllers\Concerns;

use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Modules\Procurement\Exceptions\ProcurementException;
use Modules\Procurement\Services\Procurements;

/**
 * The unit in the address (visible to the context), its company, and
 * records only of the unit and the units below it; anything else is the
 * same 404.
 */
trait FindsProcurement
{
    use FindsVisibleOrganizations;

    /**
     * @return array{0: Organization, 1: Organization}
     */
    protected function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, app(Procurements::class)->companyOf($unit)];
    }

    /** @return list<string> */
    protected function unitIds(Organization $unit): array
    {
        return app(Procurements::class)->subtreeIds($unit);
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    protected function recordIn(string $class, Organization $unit, Organization $company, string $id, string $what): Model
    {
        $record = app(Procurements::class)->query($class, $company)->whereKey($id)->first();
        if ($record === null || ! in_array($record->unit_id, $this->unitIds($unit), true)) {
            throw ProcurementException::notFound($what);
        }

        return $record;
    }

    /** A unit at or below the one in the address (default: that one), never a group. */
    protected function targetUnit(Organization $unit, ?string $id): Organization
    {
        if ($id === null || $id === $unit->getKey()) {
            app(Procurements::class)->companyOf($unit);

            return $unit;
        }
        if (! in_array($id, $this->unitIds($unit), true)) {
            throw ProcurementException::notFound('unit');
        }

        return app(Procurements::class)->unit($id);
    }

    protected function unitOf(string $id): Organization
    {
        return app(Procurements::class)->unit($id);
    }
}
