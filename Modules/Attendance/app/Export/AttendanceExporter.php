<?php

namespace Modules\Attendance\Export;

use App\Platform\DataExport\Contracts\ExportsModuleData;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Model;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Attendance\Models\Correction;
use Modules\Attendance\Models\Holiday;
use Modules\Attendance\Models\Location;
use Modules\Attendance\Models\Punch;
use Modules\Attendance\Models\Roster;
use Modules\Attendance\Models\Shift;
use Modules\Attendance\Models\Timer;
use Modules\Attendance\Models\TimerMark;

/**
 * Attendance in the client's data export: shifts, holidays, rosters,
 * punches (voided ones marked), days, timers and corrections. Runs without a tenant
 * context, reading the client's own database for the organizations given.
 */
class AttendanceExporter implements ExportsModuleData
{
    public function moduleKey(): string
    {
        return 'attendance';
    }

    public function export(Organization $organization, array $organizationIds): array
    {
        return [
            'shifts' => $this->rows(Shift::class, $organization, $organizationIds, fn (Shift $shift) => [
                'id' => $shift->getKey(), 'organization_id' => $shift->organization_id, 'code' => $shift->code,
                'name' => json_encode($shift->texts('name'), JSON_UNESCAPED_UNICODE), 'start_minute' => $shift->start_minute,
                'end_minute' => $shift->end_minute, 'second_start_minute' => $shift->second_start_minute, 'second_end_minute' => $shift->second_end_minute, 'break_minutes' => $shift->break_minutes, 'is_active' => $shift->is_active,
            ]),
            'holidays' => $this->rows(Holiday::class, $organization, $organizationIds, fn (Holiday $holiday) => [
                'id' => $holiday->getKey(), 'organization_id' => $holiday->organization_id, 'unit_id' => $holiday->unit_id,
                'on' => $holiday->on->toDateString(), 'name' => json_encode($holiday->texts('name'), JSON_UNESCAPED_UNICODE),
            ]),
            'rosters' => $this->rows(Roster::class, $organization, $organizationIds, fn (Roster $roster) => [
                'id' => $roster->getKey(), 'employee_id' => $roster->employee_id, 'shift_id' => $roster->shift_id,
                'from' => $roster->from->toDateString(), 'to' => $roster->to?->toDateString(),
            ]),
            'punches' => $this->rows(Punch::class, $organization, $organizationIds, fn (Punch $punch) => [
                'id' => $punch->getKey(), 'unit_id' => $punch->unit_id, 'employee_id' => $punch->employee_id,
                'punched_at' => $punch->punched_at->toIso8601String(), 'source' => $punch->source, 'note' => $punch->note,
                'voided' => $punch->voided_at !== null, 'void_reason' => $punch->void_reason,
                'latitude_micro' => $punch->latitude_micro, 'longitude_micro' => $punch->longitude_micro,
                'accuracy_m' => $punch->accuracy_m, 'distance_m' => $punch->distance_m, 'location_id' => $punch->location_id,
            ]),
            'locations' => $this->rows(Location::class, $organization, $organizationIds, fn (Location $location) => [
                'id' => $location->getKey(), 'unit_id' => $location->unit_id, 'name' => $location->name,
                'latitude_micro' => $location->latitude_micro, 'longitude_micro' => $location->longitude_micro,
                'radius_m' => $location->radius_m, 'is_active' => $location->is_active,
            ]),
            'days' => $this->rows(AttendanceDay::class, $organization, $organizationIds, fn (AttendanceDay $day) => [
                'id' => $day->getKey(), 'unit_id' => $day->unit_id, 'employee_id' => $day->employee_id,
                'work_date' => $day->work_date->toDateString(), 'status' => $day->status->value, 'leave' => $day->leave,
                'first_in_at' => $day->first_in_at?->toIso8601String(), 'last_out_at' => $day->last_out_at?->toIso8601String(),
                'parts' => $day->parts === null ? null : json_encode($day->parts),
                'worked_minutes' => $day->worked_minutes, 'late_minutes' => $day->late_minutes, 'early_minutes' => $day->early_minutes, 'overtime_minutes' => $day->overtime_minutes,
            ]),
            'timers' => $this->rows(Timer::class, $organization, $organizationIds, fn (Timer $timer) => [
                'id' => $timer->getKey(), 'unit_id' => $timer->unit_id, 'employee_id' => $timer->employee_id, 'work_date' => $timer->work_date->toDateString(),
                'status' => $timer->status, 'flag' => $timer->flag, 'started_at' => $timer->started_at->toIso8601String(), 'ended_at' => $timer->ended_at?->toIso8601String(),
                'break_seconds' => $timer->break_seconds, 'worked_minutes' => $timer->worked_minutes, 'review_note' => $timer->review_note,
            ]),
            'timer_marks' => $this->rows(TimerMark::class, $organization, $organizationIds, fn (TimerMark $mark) => [
                'id' => $mark->getKey(), 'timer_id' => $mark->timer_id, 'employee_id' => $mark->employee_id, 'step' => $mark->step,
                'marked_at' => $mark->marked_at->toIso8601String(), 'source' => $mark->source, 'latitude_micro' => $mark->latitude_micro,
                'longitude_micro' => $mark->longitude_micro, 'accuracy_m' => $mark->accuracy_m, 'distance_m' => $mark->distance_m, 'location_id' => $mark->location_id, 'place_name' => $mark->place_name,
            ]),
            'corrections' => $this->rows(Correction::class, $organization, $organizationIds, fn (Correction $correction) => [
                'id' => $correction->getKey(), 'employee_id' => $correction->employee_id, 'work_date' => $correction->work_date->toDateString(),
                'in_at' => $correction->in_at?->toIso8601String(), 'out_at' => $correction->out_at?->toIso8601String(),
                'reason' => $correction->reason, 'status' => $correction->status, 'decision_note' => $correction->decision_note,
            ]),
        ];
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @param  list<string>  $organizationIds
     * @param  callable(T): array<string, scalar|null>  $row
     * @return iterable<array<string, scalar|null>>
     */
    private function rows(string $model, Organization $organization, array $organizationIds, callable $row): iterable
    {
        foreach (array_chunk($organizationIds, 500) as $chunk) {
            foreach ($model::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)->whereIn('organization_id', $chunk)->orderBy('id')->lazy(500) as $record) {
                yield $row($record);
            }
        }
    }
}
