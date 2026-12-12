<?php

namespace Modules\Attendance\Services;

use App\Platform\Rules\RuleContext;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Attendance\Contracts\LeaveSource;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Exceptions\AttendanceException;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Attendance\Models\Holiday;
use Modules\Attendance\Models\Punch;
use Modules\Attendance\Models\Roster;
use Modules\Attendance\Models\Shift;
use Modules\Attendance\Models\Timer;
use Modules\Hrm\Directory\EmployeeRecord;

/**
 * Works out and keeps each employee's days (att_days).
 *
 * A day belongs to the shift rostered for it: punches from the rule's
 * minutes before the shift starts (accounting.early_punch_minutes) up to the
 * same time a day later count for it, so a night shift ending the next
 * morning is one day, dated the day it started. Without a shift the local
 * calendar day counts. Weekends (rule attendance.weekend_days at the
 * employee's unit) and holidays of the company or the unit are days off.
 * Days before joining or after leaving are not kept. A day with timers (ATT-4)
 * goes by the hours they counted; gate punches of that day do not change it.
 * A split shift (ATT-5) goes by its two parts.
 */
class Days
{
    /** Longest range worked out at once. */
    public const MAX_RANGE_DAYS = 62;

    private const WEEKDAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    public function __construct(
        private Workplace $workplace,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private TimerMode $timers,
    ) {}

    /** Work out one employee's day and keep it (null: not employed that day). */
    public function compute(Organization $company, EmployeeRecord $employee, CarbonImmutable $day, ?CarbonImmutable $now = null): ?AttendanceDay
    {
        $day = CarbonImmutable::parse($day->toDateString(), 'UTC');
        if (! $employee->employedOn($day)) {
            return null;
        }

        $unit = Organization::query()->findOrFail($employee->unitId);
        $context = $this->contexts->forOrganization($unit);
        $shift = $this->shiftOn($company, $employee->id, $day);
        $window = $this->window($company, $shift, $day, (int) $this->rules->get('attendance.early_punch_minutes', $context));

        $punches = $this->workplace->query(Punch::class, $company)->where('employee_id', $employee->id)->whereNull('voided_at')
            ->where('punched_at', '>=', $window[0])->where('punched_at', '<', $window[1])
            ->orderBy('punched_at')->pluck('punched_at')->map(fn ($at) => CarbonImmutable::parse($at, 'UTC'))->values()->all();

        $now ??= CarbonImmutable::now();
        $timers = $this->timers->timers($company, $employee->id, $day);
        $timed = $timers->isNotEmpty() || ($punches === [] && $this->timers->onDay($company, $unit, $day, $now));
        $result = $timed
            ? $this->timedDay($company, $unit, $employee->id, $day, $timers, $now, $context)
            : $this->shiftDay($company, $unit, $employee->id, $day, $shift, $punches, $now, $context);

        $row = $this->workplace->query(AttendanceDay::class, $company)->where('employee_id', $employee->id)->where('work_date', $day->toDateString())->first()
            ?? new AttendanceDay(['organization_id' => $company->getKey(), 'employee_id' => $employee->id, 'work_date' => $day->toDateString()]);
        $row->fill(['parts' => null, ...$result, 'unit_id' => $employee->unitId, 'shift_id' => $shift?->getKey()])->save();

        return $row;
    }

    /**
     * @param  list<CarbonImmutable>  $punches
     * @return array<string, mixed>
     */
    private function shiftDay(Organization $company, Organization $unit, string $employeeId, CarbonImmutable $day, ?Shift $shift, array $punches, CarbonImmutable $now, RuleContext $context): array
    {
        $off = $this->dayOff($company, $unit, $day, $context);
        $rules = [
            'grace' => (int) $this->rules->get('attendance.late_grace_minutes', $context),
            'half_day' => (int) $this->rules->get('attendance.half_day_after_minutes', $context),
            'overtime_min' => (int) $this->rules->get('attendance.overtime_min_minutes', $context),
            'early_grace' => (int) $this->rules->get('attendance.early_leave_grace_minutes', $context),
        ];
        $leave = $this->leaveOn($company, $employeeId, $day);
        if ($shift === null) {
            return DayCalculator::day(null, $off, $punches, $now, $rules, $leave);
        }

        $at = fn (int $minute) => $this->workplace->at($company, $day->addDays(intdiv($minute, 1440)), $minute % 1440);
        $parts = array_map(fn (array $part) => ['start' => $at($part[0]), 'end' => $at($part[1])], $shift->parts());

        return $shift->split()
            ? SplitDayCalculator::day(['parts' => $parts, 'expected' => $shift->expectedMinutes()], $off, $punches, $now, $rules, $leave)
            : DayCalculator::day([...$parts[0], 'break' => $shift->break_minutes, 'expected' => $shift->expectedMinutes()], $off, $punches, $now, $rules, $leave);
    }

    /**
     * @param  Collection<int, Timer>  $timers
     * @return array<string, mixed>
     */
    private function timedDay(Organization $company, Organization $unit, string $employeeId, CarbonImmutable $day, Collection $timers, CarbonImmutable $now, RuleContext $context): array
    {
        return TimerDayCalculator::day(
            $timers->map(fn (Timer $timer) => [
                'start' => $timer->started_at, 'end' => $timer->open() ? null : $timer->ended_at,
                'worked' => $timer->worked_minutes, 'held' => $timer->status === Timer::HELD,
            ])->values()->all(),
            $this->dayOff($company, $unit, $day, $context),
            $now->greaterThanOrEqualTo($this->workplace->at($company, $day->addDay(), 0)),
            [
                'full' => (int) $this->rules->get('attendance.timer_full_day_minutes', $context),
                'half' => (int) $this->rules->get('attendance.timer_half_day_minutes', $context),
                'overtime_min' => (int) $this->rules->get('attendance.overtime_min_minutes', $context),
            ],
            $this->leaveOn($company, $employeeId, $day),
        );
    }

    /**
     * Work out a range of days for some employees (oldest first).
     *
     * @param  list<EmployeeRecord>  $employees
     * @return Collection<int, AttendanceDay>
     */
    public function computeRange(Organization $company, array $employees, CarbonImmutable $from, CarbonImmutable $to, ?CarbonImmutable $now = null): Collection
    {
        if ($from->greaterThan($to) || $from->diffInDays($to) >= self::MAX_RANGE_DAYS) {
            throw AttendanceException::rangeTooLong(self::MAX_RANGE_DAYS);
        }

        $days = collect();
        foreach ($employees as $employee) {
            for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
                if ($row = $this->compute($company, $employee, $day, $now)) {
                    $days->push($row);
                }
            }
        }

        return $days;
    }

    /**
     * Approved leave that day from the modules that keep it (tagged
     * "attendance.leave_sources"; Leave), when such a module is on.
     *
     * @return array{paid: bool, half: bool}|null
     */
    private function leaveOn(Organization $company, string $employeeId, CarbonImmutable $day): ?array
    {
        foreach (app()->tagged('attendance.leave_sources') as $source) {
            if ($source instanceof LeaveSource && ($leave = $source->leaveOn($company, $employeeId, $day)) !== null) {
                return $leave;
            }
        }

        return null;
    }

    /**
     * The work day a punch at this instant belongs to: the day before while its
     * window is still open (a night shift checked out after midnight, or any
     * shift before the next day's window opens), else the instant's local day.
     */
    public function workDayAt(Organization $company, EmployeeRecord $employee, CarbonImmutable $instant): CarbonImmutable
    {
        $day = $this->workplace->dayOf($company, $instant);
        $before = $day->subDay();
        $context = $this->contexts->forOrganization(Organization::query()->findOrFail($employee->unitId));
        $window = $this->window($company, $this->shiftOn($company, $employee->id, $before), $before, (int) $this->rules->get('attendance.early_punch_minutes', $context));

        return $instant->greaterThanOrEqualTo($window[0]) && $instant->lessThan($window[1]) ? $before : $day;
    }

    /** Work out again the days a punch may belong to (its local day, and the day before for night shifts). */
    public function touch(Organization $company, EmployeeRecord $employee, CarbonImmutable $instant): void
    {
        $day = $this->workplace->dayOf($company, $instant);
        $this->compute($company, $employee, $day->subDay());
        $this->compute($company, $employee, $day);
    }

    /** The shift rostered for a day, or null (no roster, or a roster without fixed hours). */
    public function shiftOn(Organization $company, string $employeeId, CarbonImmutable $day): ?Shift
    {
        $date = $day->toDateString();
        $roster = $this->workplace->query(Roster::class, $company)->where('employee_id', $employeeId)
            ->where('from', '<=', $date)->where(fn ($query) => $query->whereNull('to')->orWhere('to', '>=', $date))
            ->orderByDesc('from')->first();

        return $roster?->shift_id === null ? null : $this->workplace->query(Shift::class, $company)->find($roster->shift_id);
    }

    /** Weekend or holiday for the unit that day, or null for a working day. */
    public function dayOff(Organization $company, Organization $unit, CarbonImmutable $day, $context = null): ?DayStatus
    {
        $units = [...$unit->ancestorIds(), $unit->getKey()];
        $holiday = $this->workplace->query(Holiday::class, $company)->where('on', $day->toDateString())
            ->where(fn ($query) => $query->whereNull('unit_id')->orWhereIn('unit_id', $units))->exists();
        if ($holiday) {
            return DayStatus::Holiday;
        }

        $weekend = (array) $this->rules->get('attendance.weekend_days', $context ?? $this->contexts->forOrganization($unit));

        return in_array(self::WEEKDAYS[$day->dayOfWeek], $weekend, true) ? DayStatus::Weekend : null;
    }

    /**
     * Instants whose punches count for the day: [from, until).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function window(Organization $company, ?Shift $shift, CarbonImmutable $day, int $early): array
    {
        $start = $shift === null ? $this->workplace->at($company, $day, 0) : $this->workplace->at($company, $day, $shift->start_minute)->subMinutes($early);

        return [$start, $start->addDay()];
    }
}
