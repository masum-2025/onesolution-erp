<?php

namespace Modules\Calendar\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Directory\StaffHolidays;
use Modules\Calendar\Exceptions\CalendarException;
use Modules\StudentAttendance\Directory\SchoolHolidays;

/**
 * Holidays added from the calendar: students' (kept by Student attendance)
 * and staff's (kept by Attendance), through their public services, so each
 * module keeps its own days, checks and audit. Adding needs calendar.holidays
 * and that module's own manage permission at the unit. A public holiday list
 * is imported day by day; a day already there is skipped, never doubled.
 */
class Holidays
{
    public const TARGETS = ['school', 'staff'];

    /** Longest holiday in one entry (a long vacation; staff days are one row per day). */
    public const MAX_DAYS = 120;

    public function __construct(private Place $place, private Sources $sources, private AuditLogger $audit) {}

    /** Whether a person may add or remove holidays of a kind at a unit. */
    public function may(Organization $company, Organization $unit, User $user, string $target): bool
    {
        if (! Gate::forUser($user)->allows('calendar.holidays', $unit)) {
            return false;
        }

        return match ($target) {
            'school' => $this->sources->school($company) && Gate::forUser($user)->allows('student_attendance.manage', $unit),
            'staff' => $this->sources->staff($company) && Gate::forUser($user)->allows('attendance.manage', $unit),
            default => false,
        };
    }

    /**
     * Add one holiday to each target (from a campus, the campus's).
     *
     * @param  list<string>  $targets
     * @param  array{starts_on: string, ends_on?: ?string, name: array<string, string>, level_ids?: list<string>}  $data
     * @return array{school: int, staff: int}
     */
    public function add(Organization $company, Organization $unit, User $actor, array $targets, array $data): array
    {
        $this->mustAll($company, $unit, $actor, $targets);
        $unitId = $unit->getKey() === $company->getKey() ? null : $unit->getKey();
        $counts = ['school' => 0, 'staff' => 0];

        return $this->place->transaction($company, function () use ($company, $actor, $targets, $data, $unitId, $counts) {
            foreach ($targets as $target) {
                $counts[$target] += $this->addOne($company, $actor, $target, $unitId, $data);
            }

            return $counts;
        });
    }

    public function remove(Organization $company, Organization $unit, User $actor, string $target, string $id): void
    {
        $this->mustAll($company, $unit, $actor, [$target]);
        $units = $unit->getKey() === $company->getKey() ? null : $this->place->subtreeIds($unit);
        $removed = $target === 'school'
            ? app(SchoolHolidays::class)->remove($company, $id, $units, $actor)
            : app(StaffHolidays::class)->remove($company, $id, $units, $actor);
        if (! $removed) {
            throw CalendarException::notFound('holiday');
        }
    }

    /**
     * Import chosen public holidays (each day possibly moved) into the targets.
     *
     * @param  list<string>  $targets
     * @param  list<array{key: string, starts_on: string, ends_on?: ?string, name: array<string, string>}>  $days
     * @return array{school: int, staff: int, skipped: int}
     */
    public function import(Organization $company, Organization $unit, User $actor, string $country, int $year, array $targets, array $days): array
    {
        $this->mustAll($company, $unit, $actor, $targets);
        $unitId = $unit->getKey() === $company->getKey() ? null : $unit->getKey();

        $counts = $this->place->transaction($company, function () use ($company, $actor, $targets, $days, $unitId) {
            $counts = ['school' => 0, 'staff' => 0, 'skipped' => 0];
            foreach ($days as $day) {
                foreach ($targets as $target) {
                    $added = $this->addOne($company, $actor, $target, $unitId, $day, skipExisting: true);
                    $counts[$target] += $added;
                    $counts['skipped'] += $added === 0 ? 1 : 0;
                }
            }

            return $counts;
        });
        $this->audit->record('calendar.holidays_imported', null, new: [
            'country' => $country, 'year' => $year, 'targets' => $targets, 'days' => array_column($days, 'key'), ...$counts,
        ], actor: $actor, organizationId: $company->getKey());

        return $counts;
    }

    /** @return int Rows added (a staff holiday is one row per day). */
    private function addOne(Organization $company, User $actor, string $target, ?string $unitId, array $data, bool $skipExisting = false): int
    {
        $from = CarbonImmutable::parse($data['starts_on'], 'UTC');
        $to = CarbonImmutable::parse($data['ends_on'] ?? $data['starts_on'], 'UTC');
        if ($target === 'school') {
            $school = app(SchoolHolidays::class);
            if ($skipExisting && collect($school->between($company, $unitId === null ? null : [$unitId], $from, $to))
                ->contains(fn (array $row) => $row['starts_on'] === $from->toDateString() && $row['unit_id'] === $unitId)) {
                return 0;
            }
            $school->add($company, ['unit_id' => $unitId, 'starts_on' => $from->toDateString(), 'ends_on' => $to->toDateString(),
                'name' => $data['name'], 'level_ids' => $data['level_ids'] ?? []], $actor);

            return 1;
        }
        $staff = app(StaffHolidays::class);
        $added = 0;
        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            if ($skipExisting && $staff->has($company, $unitId, $day->toDateString())) {
                continue;
            }
            $staff->add($company, ['unit_id' => $unitId, 'on' => $day->toDateString(), 'name' => $data['name']], $actor);
            $added++;
        }

        return $added;
    }

    /** @param  list<string>  $targets */
    private function mustAll(Organization $company, Organization $unit, User $actor, array $targets): void
    {
        foreach ($targets as $target) {
            if ($target === 'school' && ! $this->sources->school($company)) {
                throw CalendarException::holidaysOff('school');
            }
            if ($target === 'staff' && ! $this->sources->staff($company)) {
                throw CalendarException::holidaysOff('staff');
            }
            if (! $this->may($company, $unit, $actor, $target)) {
                Gate::forUser($actor)->authorize($target === 'school' ? 'student_attendance.manage' : 'attendance.manage', $unit);
                Gate::forUser($actor)->authorize('calendar.holidays', $unit);
            }
        }
    }
}
