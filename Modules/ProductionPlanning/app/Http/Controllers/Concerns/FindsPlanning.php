<?php

namespace Modules\ProductionPlanning\Http\Controllers\Concerns;

use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Modules\ProductionPlanning\Exceptions\PlanningException;
use Modules\ProductionPlanning\Services\Capacities;
use Modules\ProductionPlanning\Services\Planner;

/**
 * The unit in the address (visible to the context), its company, and
 * records and lines only of the unit and the units below it; anything else
 * is the same 404.
 */
trait FindsPlanning
{
    use FindsVisibleOrganizations;

    /**
     * @return array{0: Organization, 1: Organization}
     */
    protected function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, app(Planner::class)->companyOf($unit)];
    }

    /** @return list<string> */
    protected function unitIds(Organization $unit): array
    {
        return app(Planner::class)->subtreeIds($unit);
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    protected function recordIn(string $class, Organization $unit, Organization $company, string $id, string $what): Model
    {
        $record = app(Planner::class)->query($class, $company)->whereKey($id)->first();
        if ($record === null || ! in_array($record->unit_id, $this->unitIds($unit), true)) {
            throw PlanningException::notFound($what);
        }

        return $record;
    }

    /**
     * A line (work centre) of the unit or below.
     *
     * @return array{id: string, unit_id: string, code: string, name: string, machines: int, is_active: bool}
     */
    protected function lineIn(Organization $unit, Organization $company, string $id): array
    {
        $line = app(Capacities::class)->line($company, $id);
        if (! in_array($line['unit_id'], $this->unitIds($unit), true)) {
            throw PlanningException::notFound('line');
        }

        return $line;
    }

    /** A unit at or below the one in the address (default: that one), never a group. */
    protected function targetUnit(Organization $unit, ?string $id): Organization
    {
        if ($id === null || $id === $unit->getKey()) {
            app(Planner::class)->companyOf($unit);

            return $unit;
        }
        if (! in_array($id, $this->unitIds($unit), true)) {
            throw PlanningException::notFound('unit');
        }

        return app(Planner::class)->unit($id);
    }

    protected function unitOf(string $id): Organization
    {
        return app(Planner::class)->unit($id);
    }
}
