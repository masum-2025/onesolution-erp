<?php

namespace Modules\FieldForce\Export;

use App\Platform\DataExport\Contracts\ExportsModuleData;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Modules\FieldForce\Models\Visit;

/** Field force in the client's data export: the visits. Runs without a tenant context, for the organizations given. */
class FieldForceExporter implements ExportsModuleData
{
    public function moduleKey(): string
    {
        return 'field_force';
    }

    public function export(Organization $organization, array $organizationIds): array
    {
        return ['visits' => $this->visits($organization, $organizationIds)];
    }

    /**
     * @param  list<string>  $organizationIds
     * @return iterable<array<string, scalar|null>>
     */
    private function visits(Organization $organization, array $organizationIds): iterable
    {
        foreach (array_chunk($organizationIds, 500) as $chunk) {
            foreach (Visit::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)->whereIn('organization_id', $chunk)->orderBy('id')->lazy(500) as $visit) {
                yield [
                    'id' => $visit->getKey(), 'unit_id' => $visit->unit_id, 'employee_id' => $visit->employee_id, 'timer_id' => $visit->timer_id,
                    'dealer_id' => $visit->dealer_id, 'territory_id' => $visit->territory_id, 'work_date' => $visit->work_date->toDateString(),
                    'started_at' => $visit->started_at->toIso8601String(), 'ended_at' => $visit->ended_at?->toIso8601String(),
                    'outcome' => $visit->outcome, 'note' => $visit->note, 'place_check' => $visit->place_check, 'is_short' => $visit->is_short,
                    'latitude_micro' => $visit->latitude_micro, 'longitude_micro' => $visit->longitude_micro,
                    'accuracy_m' => $visit->accuracy_m, 'distance_m' => $visit->distance_m, 'source' => $visit->source,
                ];
            }
        }
    }
}
