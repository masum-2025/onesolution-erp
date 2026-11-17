<?php

namespace Modules\Attendance\Directory;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\Attendance\Models\Holiday;
use Modules\Attendance\Services\Schedules;
use Modules\Attendance\Services\Workplace;

/**
 * Attendance's public service for the staff's days off (the Calendar shows
 * them and adds new ones here). The days stay this module's own: adding and
 * removing go through its Schedules service, so the audit log and the
 * attendance days follow. Plain arrays only; every lookup names the company.
 */
class StaffHolidays
{
    public function __construct(private Workplace $workplace, private Schedules $schedules) {}

    /**
     * Days off between two days for these units (null: every unit) and the whole company's.
     *
     * @param  list<string>|null  $unitIds
     * @return list<array{id: string, unit_id: ?string, on: string, name: array<string, string>}>
     */
    public function between(Organization $company, ?array $unitIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->workplace->query(Holiday::class, $company)
            ->whereBetween('on', [$from->toDateString(), $to->toDateString()])
            ->when($unitIds !== null, fn ($query) => $query->where(fn ($inner) => $inner->whereNull('unit_id')->orWhereIn('unit_id', $unitIds)))
            ->orderBy('on')->get()
            ->map(fn (Holiday $holiday) => $this->row($holiday))->values()->all();
    }

    /**
     * Add a day off (unit_id null: the whole company).
     *
     * @param  array{unit_id?: ?string, on: string, name: array<string, string>}  $data
     * @return array<string, mixed>
     */
    public function add(Organization $company, array $data, User $actor): array
    {
        return $this->row($this->schedules->addHoliday($company, ['unit_id' => $data['unit_id'] ?? null, 'on' => $data['on'], 'name' => $data['name']], $actor));
    }

    /** Whether the company (or the unit) already has a day off on that day. */
    public function has(Organization $company, ?string $unitId, string $on): bool
    {
        return $this->workplace->query(Holiday::class, $company)->where('on', $on)
            ->where(fn ($query) => $query->whereNull('unit_id')->when($unitId !== null, fn ($or) => $or->orWhere('unit_id', $unitId)))->exists();
    }

    /** Remove a day off of these units (null: any). False when there is none. */
    public function remove(Organization $company, string $id, ?array $unitIds, User $actor): bool
    {
        $holiday = $this->workplace->query(Holiday::class, $company)->whereKey($id)
            ->when($unitIds !== null, fn ($query) => $query->where(fn ($inner) => $inner->whereNull('unit_id')->orWhereIn('unit_id', $unitIds)))->first();
        if ($holiday === null) {
            return false;
        }
        $this->schedules->removeHoliday($company, $holiday, $actor);

        return true;
    }

    /** @return array<string, mixed> */
    private function row(Holiday $holiday): array
    {
        return ['id' => $holiday->getKey(), 'unit_id' => $holiday->unit_id, 'on' => $holiday->on->toDateString(), 'name' => $holiday->texts('name')];
    }
}
