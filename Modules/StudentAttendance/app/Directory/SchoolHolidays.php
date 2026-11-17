<?php

namespace Modules\StudentAttendance\Directory;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\StudentAttendance\Models\Holiday;
use Modules\StudentAttendance\Services\Calendar;
use Modules\StudentAttendance\Services\Register;

/**
 * Student attendance's public service for the institution's holidays (the
 * Calendar shows them and adds new ones here; Exams warns about a paper on
 * one). The days stay this module's own: adding and removing go through its
 * Calendar service, so the audit log and the attendance sheets follow.
 * Plain arrays only; every lookup names the institution.
 */
class SchoolHolidays
{
    public function __construct(private Register $register, private Calendar $calendar) {}

    /**
     * Holidays touching these days for these campuses (null: every campus) and the whole institution's.
     *
     * @param  list<string>|null  $unitIds
     * @return list<array{id: string, unit_id: ?string, starts_on: string, ends_on: string, name: array<string, string>, level_ids: ?list<string>}>
     */
    public function between(Organization $company, ?array $unitIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->register->query(Holiday::class, $company)
            ->when($unitIds !== null, fn ($query) => $query->where(fn ($inner) => $inner->whereNull('unit_id')->orWhereIn('unit_id', $unitIds)))
            ->whereDate('starts_on', '<=', $to->toDateString())->whereDate('ends_on', '>=', $from->toDateString())
            ->orderBy('starts_on')->get()
            ->map(fn (Holiday $holiday) => $this->row($holiday))->values()->all();
    }

    /**
     * Add a holiday (unit_id null: the whole institution; level_ids empty: every class).
     *
     * @param  array{unit_id?: ?string, starts_on: string, ends_on?: ?string, name: array<string, string>, level_ids?: list<string>}  $data
     * @return array<string, mixed>
     */
    public function add(Organization $company, array $data, User $actor): array
    {
        return $this->row($this->calendar->addHoliday($company, $data, $actor));
    }

    /** Remove a holiday of these campuses (null: any). False when there is none. */
    public function remove(Organization $company, string $id, ?array $unitIds, User $actor): bool
    {
        $holiday = $this->register->query(Holiday::class, $company)->whereKey($id)
            ->when($unitIds !== null, fn ($query) => $query->where(fn ($inner) => $inner->whereNull('unit_id')->orWhereIn('unit_id', $unitIds)))->first();
        if ($holiday === null) {
            return false;
        }
        $this->calendar->removeHoliday($company, $holiday, $actor);

        return true;
    }

    /** The holiday's name when a class at a campus is off on that day for a holiday (weekly days off aside). */
    public function on(Organization $company, string $unitId, ?string $levelId, CarbonImmutable $day): ?array
    {
        return $this->calendar->dayOff($company, $unitId, $levelId, $day)['holiday'];
    }

    /** @return array<string, mixed> */
    private function row(Holiday $holiday): array
    {
        return [
            'id' => $holiday->getKey(), 'unit_id' => $holiday->unit_id,
            'starts_on' => $holiday->starts_on->toDateString(), 'ends_on' => $holiday->ends_on->toDateString(),
            'name' => $holiday->texts('name'), 'level_ids' => $holiday->level_ids,
        ];
    }
}
