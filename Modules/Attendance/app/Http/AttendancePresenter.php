<?php

namespace Modules\Attendance\Http;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Attendance\Models\Correction;
use Modules\Attendance\Models\Holiday;
use Modules\Attendance\Models\Location;
use Modules\Attendance\Models\Punch;
use Modules\Attendance\Models\Roster;
use Modules\Attendance\Models\Shift;
use Modules\Attendance\Models\Timer;
use Modules\Attendance\Models\TimerMark;
use Modules\Hrm\Directory\EmployeeRecord;

/**
 * API shapes of attendance. Instants are ISO 8601 (UTC); the app shows them
 * in the company's time. Days are plain dates.
 */
class AttendancePresenter
{
    /**
     * @return array<string, mixed>
     */
    public function shift(Shift $shift): array
    {
        return [
            'id' => $shift->getKey(),
            'code' => $shift->code,
            'name' => $shift->name,
            'names' => $shift->texts('name'),
            'start_minute' => $shift->start_minute,
            'end_minute' => $shift->end_minute,
            'second_start_minute' => $shift->second_start_minute,
            'second_end_minute' => $shift->second_end_minute,
            'break_minutes' => $shift->break_minutes,
            'overnight' => $shift->overnight(),
            'expected_minutes' => $shift->expectedMinutes(),
            'is_active' => $shift->is_active,
            'version' => $shift->version,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function holiday(Holiday $holiday): array
    {
        return [
            'id' => $holiday->getKey(),
            'on' => $holiday->on->toDateString(),
            'name' => $holiday->name,
            'names' => $holiday->texts('name'),
            'unit_id' => $holiday->unit_id,
            'unit_name' => $holiday->unit_id === null ? null : Organization::query()->find($holiday->unit_id)?->displayName(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function roster(Roster $roster, ?Shift $shift): array
    {
        return [
            'id' => $roster->getKey(),
            'employee_id' => $roster->employee_id,
            'shift_id' => $roster->shift_id,
            'shift_code' => $shift?->code,
            'shift_name' => $shift?->name,
            'from' => $roster->from->toDateString(),
            'to' => $roster->to?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function punch(Punch $punch): array
    {
        return [
            'id' => $punch->getKey(),
            'employee_id' => $punch->employee_id,
            'punched_at' => $punch->punched_at->toIso8601String(),
            'source' => $punch->source,
            // in, break_start, break_end, out; null for machines, HR and older taps.
            'kind' => $punch->kind,
            'note' => $punch->note,
            'voided' => $punch->voided_at !== null,
            'void_reason' => $punch->void_reason,
            // How far from the workplace and how sure the phone was; the point itself is never sent.
            'distance_m' => $punch->distance_m,
            'accuracy_m' => $punch->accuracy_m,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function location(Location $location, ?string $unitName = null): array
    {
        return [
            'id' => $location->getKey(),
            'unit_id' => $location->unit_id,
            'unit_name' => $unitName,
            'name' => $location->name,
            'latitude_micro' => $location->latitude_micro,
            'longitude_micro' => $location->longitude_micro,
            'radius_m' => $location->radius_m,
            'is_active' => $location->is_active,
            'version' => $location->version,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function day(AttendanceDay $day, ?EmployeeRecord $employee = null): array
    {
        return [
            'employee_id' => $day->employee_id,
            ...($employee === null ? [] : ['employee_name' => $employee->name, 'employee_code' => $employee->code]),
            'work_date' => $day->work_date->toDateString(),
            'status' => $day->status->value,
            'leave' => $day->leave,
            'shift_id' => $day->shift_id,
            'first_in_at' => $day->first_in_at?->toIso8601String(),
            'last_out_at' => $day->last_out_at?->toIso8601String(),
            'parts' => $day->parts,
            'worked_minutes' => $day->worked_minutes,
            'late_minutes' => $day->late_minutes,
            'early_minutes' => $day->early_minutes,
            'overtime_minutes' => $day->overtime_minutes,
            // Break measured from break taps (null: none tapped, the shift's break counted).
            'break_minutes' => $day->break_minutes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function correction(Correction $correction, ?EmployeeRecord $employee = null, bool $canDecide = false): array
    {
        return [
            'id' => $correction->getKey(),
            'employee_id' => $correction->employee_id,
            ...($employee === null ? [] : ['employee_name' => $employee->name, 'employee_code' => $employee->code]),
            'work_date' => $correction->work_date->toDateString(),
            'in_at' => $correction->in_at?->toIso8601String(),
            'out_at' => $correction->out_at?->toIso8601String(),
            'reason' => $correction->reason,
            'status' => $correction->status,
            'decision_note' => $correction->decision_note,
            'mine' => $correction->requested_by === auth()->id(),
            'can_decide' => $canDecide,
            'version' => $correction->version,
        ];
    }

    /**
     * @param  Collection<int, TimerMark>|null  $marks  Their places only for someone who may review the timer.
     * @return array<string, mixed>
     */
    public function timer(Timer $timer, ?EmployeeRecord $employee = null, ?Collection $marks = null, bool $canReview = false): array
    {
        return [
            'id' => $timer->getKey(),
            'employee_id' => $timer->employee_id,
            ...($employee === null ? [] : ['employee_name' => $employee->name, 'employee_code' => $employee->code]),
            'work_date' => $timer->work_date->toDateString(),
            'status' => $timer->status,
            'flag' => $timer->flag,
            'waiting' => $timer->flag !== null && $timer->reviewed_at === null,
            'started_at' => $timer->started_at->toIso8601String(),
            'ended_at' => $timer->ended_at?->toIso8601String(),
            'break_started_at' => $timer->break_started_at?->toIso8601String(),
            'break_seconds' => $timer->break_seconds,
            'worked_minutes' => $timer->worked_minutes,
            'review_note' => $timer->review_note,
            'version' => $timer->version,
            ...($marks === null ? [] : [
                'can_review' => $canReview && ! $timer->open() && $timer->status !== Timer::REJECTED,
                'marks' => $marks->map(fn (TimerMark $mark) => [
                    'step' => $mark->step, 'marked_at' => $mark->marked_at->toIso8601String(), 'source' => $mark->source,
                    'accuracy_m' => $mark->accuracy_m, 'distance_m' => $mark->distance_m, 'place_name' => $mark->place_name,
                    ...($canReview ? ['latitude_micro' => $mark->latitude_micro, 'longitude_micro' => $mark->longitude_micro] : []),
                ])->values()->all(),
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function employee(EmployeeRecord $employee): array
    {
        return ['id' => $employee->id, 'code' => $employee->code, 'name' => $employee->name, 'unit_id' => $employee->unitId];
    }
}
