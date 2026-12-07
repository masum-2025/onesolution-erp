<?php

namespace Modules\FieldForce\Attendance;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\Attendance\Contracts\FieldWork;
use Modules\Attendance\Support\GeoDistance;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\FieldForce\Models\Visit;
use Modules\FieldForce\Services\Visits;

/**
 * Field work for Attendance (its FieldWork contract): starting or ending the
 * day at an active dealer or outlet of a territory the person is assigned
 * to (seeing every territory is not enough), where the rule
 * field_force.start_day_at_outlet allows it; and the visits of a timer.
 */
class OutletWork implements FieldWork
{
    /** Millionths of a degree of latitude in a metre, rounded up. */
    private const MICRO_PER_METRE = 10;

    public function __construct(private ModuleResolver $modules, private DealerDirectory $dealers, private Visits $visits) {}

    public function placeAt(Organization $company, Organization $unit, User $user, array $fix): ?array
    {
        if (! $this->modules->isEnabled('field_force', $unit) || ! (bool) $this->visits->rule('field_force.start_day_at_outlet', $unit)) {
            return null;
        }
        $radius = (int) $this->visits->rule('field_force.visit_radius_m', $unit);
        $band = $radius * self::MICRO_PER_METRE;

        return collect($this->dealers->assignedPoints($company, $user, $fix['latitude_micro'] - $band, $fix['latitude_micro'] + $band))
            ->map(fn (array $point) => [
                'id' => $point['id'], 'name' => $point['name'],
                'distance_m' => GeoDistance::metres($fix['latitude_micro'], $fix['longitude_micro'], $point['latitude_micro'], $point['longitude_micro']),
            ])->where('distance_m', '<=', $radius)->sortBy('distance_m')->first();
    }

    public function visitsIn(Organization $company, array $timerIds): ?array
    {
        if (! $this->modules->isEnabled('field_force', $company)) {
            return null;
        }

        return $this->visits->query($company)->whereIn('timer_id', $timerIds)->get(['id', 'timer_id', 'outcome'])->groupBy('timer_id')
            ->map(fn ($visits) => ['visits' => $visits->count(), 'orders' => $visits->where('outcome', Visit::ORDER)->count()])->all();
    }
}
