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

        $taps = $this->workplace->query(Punch::class, $company)->where('employee_id', $employee->id)->whereNull('voided_at')
            ->where('punched_at', '>=', $window[0])->where('punched_at', '<', $window[1])
            ->orderBy('punched_at')->get(['punched_at', 'kind'])
            ->map(fn (Punch $punch) => ['at' => CarbonImmutable::parse($punch->punched_at, 'UTC'), 'kind' => $punch->kind])->values()->all();
        // Break taps never count as in or out; the time between them is the break taken.
        [$punches, $breakTaken] = self::splitBreaks($taps);

        $now ??= CarbonImmutable::now();
        $timers = $this->timers->timers($company, $employee->id, $day);
        $timed = $timers->isNotEmpty() || ($punches === [] && $this->timers->onDay($company, $unit, $day, $now));
        $result = $timed
            ? [...$this->timedDay($company, $unit, $employee->id, $day, $timers, $now, $context), 'break_minutes' => null]
            : [...$this->shiftDay($company, $unit, $employee->id, $day, $shift, $punches, $now, $context, $breakTaken), 'break_minutes' => $breakTaken];

        $row = $this->workplace->query(AttendanceDay::class, $company)->where('employee_id', $employee->id)->where('work_date', $day->toDateString())->first()
            ?? new AttendanceDay(['organization_id' => $company->getKey(), 'employee_id' => $employee->id, 'work_date' => $day->toDateString()]);
        $row->fill(['parts' => null, ...$result, 'unit_id' => $employee->unitId, 'shift_id' => $shift?->getKey()])->save();

        return $row;
    }

    /**
     * @param  list<CarbonImmutable>  $punches
     * @return array<string, mixed>
     */
    private function shiftDay(Organization $company, Organization $unit, string $employeeId, CarbonImmutable $day, ?Shift $shift, array $punches, CarbonImmutable $now, RuleContext $context, ?int $breakTaken = null): array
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
            return DayCalculator::day(null, $off, $punches, $now, $rules, $leave, $breakTaken);
        }

        $at = fn (int $minute) => $this->workplace->at($company, $day->addDays(intdiv($minute, 1440)), $minute % 1440);
        $parts = array_map(fn (array $part) => ['start' => $at($part[0]), 'end' => $at($part[1])], $shift->parts());

        return $shift->split()
            ? SplitDayCalculator::day(['parts' => $parts, 'expected' => $shift->expectedMinutes()], $off, $punches, $now, $rules, $leave)
            : DayCalculator::day([...$parts[0], 'break' => $shift->break_minutes, 'expected' => $shift->expectedMinutes()], $off, $punches, $now, $rules, $leave, $breakTaken);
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
     * What a person's own tap would be now, for the check-in screen and the
     * check on a tap: 'in' before the day starts (or after a check-out),
     * 'break_end' while on a break, 'out' once the check-out is open, else
     * 'break_start' (leaving early is still possible, said on purpose). The
     * check-out opens attendance.checkout_open_minutes before the shift's end,
     * or that long after the check-in without a shift. A split shift keeps
     * plain in and out taps (its gap is the break): flow false.
     *
     * @return array{next: string, flow: bool, work_date: string, checkout_from: CarbonImmutable|null, on_break_since: CarbonImmutable|null}
     */
    public function selfTap(Organization $company, EmployeeRecord $employee, CarbonImmutable $now): array
    {
        $day = $this->workDayAt($company, $employee, $now);
        $context = $this->contexts->forOrganization(Organization::query()->findOrFail($employee->unitId));
        $shift = $this->shiftOn($company, $employee->id, $day);
        $window = $this->window($company, $shift, $day, (int) $this->rules->get('attendance.early_punch_minutes', $context));
        $taps = $this->workplace->query(Punch::class, $company)->where('employee_id', $employee->id)->whereNull('voided_at')
            ->where('punched_at', '>=', $window[0])->where('punched_at', '<', $window[1])->orderBy('punched_at')->get(['punched_at', 'kind']);

        $base = ['work_date' => $day->toDateString(), 'checkout_from' => null, 'on_break_since' => null];
        $first = $taps->first();
        $last = $taps->last();
        if ($shift?->split()) {
            return [...$base, 'next' => $taps->count() % 2 === 0 ? 'in' : 'out', 'flow' => false];
        }
        // Nothing yet, or checked out (a tap marked out, or an older pair of plain taps): a new check-in.
        if ($first === null || $last->kind === 'out' || ($last->kind === null && $taps->count() > 1)) {
            return [...$base, 'next' => 'in', 'flow' => true];
        }

        $open = (int) $this->rules->get('attendance.checkout_open_minutes', $context);
        $from = $shift === null
            ? CarbonImmutable::parse($first->punched_at, 'UTC')->addMinutes($open)
            : $this->workplace->at($company, $day->addDays(intdiv($shift->parts()[0][1], 1440)), $shift->parts()[0][1] % 1440)->subMinutes($open);
        $base['checkout_from'] = $from;
        if ($last->kind === 'break_start') {
            return [...$base, 'next' => 'break_end', 'flow' => true, 'on_break_since' => CarbonImmutable::parse($last->punched_at, 'UTC')];
        }

        return [...$base, 'next' => $now->greaterThanOrEqualTo($from) ? 'out' : 'break_start', 'flow' => true];
    }

    /**
     * The in/out punches of a day and the minutes of break taken: each break
     * start up to the next break end (or the check-out after it); an open break
     * without either is not counted yet. Null minutes: no break was tapped.
     *
     * @param  list<array{at: CarbonImmutable, kind: string|null}>  $taps  Sorted.
     * @return array{0: list<CarbonImmutable>, 1: int|null}
     */
    public static function splitBreaks(array $taps): array
    {
        $edges = [];
        $minutes = null;
        $since = null;
        foreach ($taps as $tap) {
            if ($tap['kind'] === 'break_start') {
                $since ??= $tap['at'];
                $minutes ??= 0;

                continue;
            }
            if ($since !== null && in_array($tap['kind'], ['break_end', 'out'], true)) {
                $minutes += (int) $since->diffInMinutes($tap['at']);
                $since = null;
            }
            if ($tap['kind'] !== 'break_end') {
                $edges[] = $tap['at'];
            }
        }

        return [$edges, $minutes];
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
