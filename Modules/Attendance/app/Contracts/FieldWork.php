<?php

namespace Modules\Attendance\Contracts;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;

/**
 * Work outside the office, from a module that keeps it (Field force),
 * tagged "attendance.field_work". Attendance never reads that module's
 * tables. Everything is empty while that module is off.
 */
interface FieldWork
{
    /**
     * The place (an outlet, a dealer point) the person may start or end the
     * day at and is at now; null when there is none.
     *
     * @param  array{latitude_micro: int, longitude_micro: int, accuracy_m: int}  $fix  Precise enough already.
     * @return array{id: string, name: string, distance_m: int}|null
     */
    public function placeAt(Organization $company, Organization $unit, User $user, array $fix): ?array;

    /**
     * Visits made in these timers; null while the module is off.
     *
     * @param  list<string>  $timerIds
     * @return array<string, array{visits: int, orders: int}>|null
     */
    public function visitsIn(Organization $company, array $timerIds): ?array;
}
