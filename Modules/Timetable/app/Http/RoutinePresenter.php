<?php

namespace Modules\Timetable\Http;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Timetable\Models\BellSchedule;
use Modules\Timetable\Models\Period;
use Modules\Timetable\Models\Room;
use Modules\Timetable\Models\Slot;
use Modules\Timetable\Models\Timetable;
use Modules\Timetable\Services\Campus;

/**
 * The routine's JSON: bell schedules, rooms, routines, classes and the names
 * a week screen shows (subjects, teachers, rooms, sections), ids as keys.
 */
class RoutinePresenter
{
    public function __construct(private AcademicDirectory $academic, private Campus $campus) {}

    /**
     * @param  Collection<int, Period>  $periods
     * @return array<string, mixed>
     */
    public function bells(BellSchedule $schedule, Collection $periods): array
    {
        return [
            'id' => $schedule->getKey(), 'unit_id' => $schedule->unit_id, 'shift_id' => $schedule->shift_id, 'name' => $schedule->texts('name'),
            'is_active' => $schedule->is_active, 'version' => $schedule->version,
            'periods' => $periods->map(fn (Period $period) => $this->period($period))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function period(Period $period): array
    {
        return [
            'id' => $period->getKey(), 'number' => $period->number, 'name' => $period->texts('name'),
            'starts_at' => $period->starts_at, 'ends_at' => $period->ends_at, 'is_break' => $period->is_break,
        ];
    }

    /** @return array<string, mixed> */
    public function room(Room $room): array
    {
        return [
            'id' => $room->getKey(), 'unit_id' => $room->unit_id, 'name' => $room->name, 'code' => $room->code, 'kind' => $room->kind,
            'capacity' => $room->capacity, 'is_active' => $room->is_active, 'version' => $room->version,
        ];
    }

    /** @return array<string, mixed> */
    public function timetable(Timetable $timetable): array
    {
        return [
            'id' => $timetable->getKey(), 'unit_id' => $timetable->unit_id, 'session_id' => $timetable->session_id, 'section_id' => $timetable->section_id,
            'level_id' => $timetable->level_id, 'bell_schedule_id' => $timetable->bell_schedule_id, 'status' => $timetable->status,
            'published_at' => $timetable->published_at?->toIso8601String(), 'version' => $timetable->version,
        ];
    }

    /** @return array<string, mixed> */
    public function slot(Slot $slot, ?string $sectionId = null): array
    {
        return [
            'id' => $slot->getKey(), 'timetable_id' => $slot->timetable_id, 'day' => $slot->day, 'period_id' => $slot->period_id,
            'starts_at' => $slot->starts_at, 'ends_at' => $slot->ends_at, 'subject_id' => $slot->subject_id, 'teacher_id' => $slot->teacher_id,
            'room_id' => $slot->room_id, 'group_label' => $slot->group_label, 'version' => $slot->version,
            ...($sectionId === null ? [] : ['section_id' => $sectionId]),
        ];
    }

    /**
     * Names of what these classes name: subjects, teachers, rooms and (for a
     * teacher's or room's week) sections with their class.
     *
     * @param  Collection<int, Slot>  $slots
     * @param  list<string>  $sectionIds
     * @return array<string, object>
     */
    public function names(Organization $company, Collection $slots, array $sectionIds = []): array
    {
        $subjects = $this->academic->subjects($company, $slots->pluck('subject_id')->unique()->values()->all());
        $rooms = $this->campus->query(Room::class, $company)->whereKey($slots->pluck('room_id')->filter()->unique()->values()->all())->get(['id', 'name', 'code']);
        $levels = collect($this->academic->levels($company))->keyBy('id');
        $sections = collect(array_unique($sectionIds))->mapWithKeys(fn (string $id) => [$id => $this->academic->section($company, $id)])->filter();

        return [
            'subjects' => (object) collect($subjects)->map(fn (array $subject) => ['code' => $subject['code'], 'name' => $subject['name']])->all(),
            'teachers' => (object) $this->academic->teacherNames($company, $slots->pluck('teacher_id')->filter()->unique()->values()->all()),
            'rooms' => (object) $rooms->mapWithKeys(fn (Room $room) => [$room->getKey() => ['name' => $room->name, 'code' => $room->code]])->all(),
            'sections' => (object) $sections->map(fn (array $section) => ['name' => $section['name'], 'level' => $levels[$section['level_id']]['name'] ?? null])->all(),
        ];
    }
}
