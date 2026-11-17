<?php

namespace Modules\Calendar\Services;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Directory\StaffHolidays;
use Modules\Calendar\Exceptions\CalendarException;
use Modules\Calendar\Models\Event;
use Modules\EducationExams\Directory\ExamDates;
use Modules\StudentAttendance\Directory\SchoolHolidays;

/**
 * One list of what is on between two days: the calendar's events, students'
 * holidays, staff days off and exam days (each only while its module is on),
 * as plain items the screens draw in a month, a week or a list.
 *
 * Staff see every event of their unit (they organise them) and, with the
 * module's own view permission, the holidays and exam days. Families see
 * only events for everyone or families of their child's campus and class,
 * the child's class holidays and its published exam days.
 */
class Agenda
{
    /** Longest span one request reads (a year and a bit, for a year list). */
    public const MAX_DAYS = 400;

    public function __construct(private Place $place, private Events $events, private Sources $sources) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function forStaff(Organization $company, Organization $unit, User $user, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $this->checkSpan($from, $to);
        $units = $unit->getKey() === $company->getKey() ? null : $this->place->subtreeIds($unit);
        $mayManage = Gate::forUser($user)->allows('calendar.manage', $unit);
        $items = $this->events->visible($company, $unit)->whereDate('starts_on', '<=', $to->toDateString())->whereDate('ends_on', '>=', $from->toDateString())
            ->orderBy('starts_on')->get()->map(fn (Event $event) => $this->event($event, $mayManage))->all();

        if ($this->sources->school($company) && Gate::forUser($user)->allows('student_attendance.view', $unit)) {
            foreach (app(SchoolHolidays::class)->between($company, $units, $from, $to) as $row) {
                $items[] = ['source' => 'school_holiday', 'id' => $row['id'], 'title' => $row['name'], 'starts_on' => $row['starts_on'], 'ends_on' => $row['ends_on'],
                    'unit_id' => $row['unit_id'], 'level_ids' => $row['level_ids']];
            }
        }
        if ($this->sources->staff($company) && Gate::forUser($user)->allows('attendance.view', $unit)) {
            foreach (app(StaffHolidays::class)->between($company, $units, $from, $to) as $row) {
                $items[] = ['source' => 'staff_holiday', 'id' => $row['id'], 'title' => $row['name'], 'starts_on' => $row['on'], 'ends_on' => $row['on'], 'unit_id' => $row['unit_id']];
            }
        }
        if ($this->sources->exams($company) && Gate::forUser($user)->allows('education_exams.view', $unit)) {
            foreach (app(ExamDates::class)->between($company, $units, $from, $to, null, withDrafts: true) as $row) {
                $items[] = $this->exam($row);
            }
        }

        return $this->sorted($items);
    }

    /**
     * What a student's family sees: a campus and a class.
     *
     * @return list<array<string, mixed>>
     */
    public function forFamily(Organization $company, string $unitId, string $levelId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $this->checkSpan($from, $to);
        $items = $this->place->query(Event::class, $company)->whereIn('audience', ['everyone', 'families'])
            ->where(fn ($query) => $query->whereNull('unit_id')->orWhere('unit_id', $unitId))
            ->whereDate('starts_on', '<=', $to->toDateString())->whereDate('ends_on', '>=', $from->toDateString())
            ->orderBy('starts_on')->get()
            ->filter(fn (Event $event) => $event->level_ids === null || in_array($levelId, $event->level_ids, true))
            ->map(fn (Event $event) => $this->event($event, false, forFamily: true))->values()->all();

        if ($this->sources->school($company)) {
            foreach (app(SchoolHolidays::class)->between($company, [$unitId], $from, $to) as $row) {
                if ($row['level_ids'] === null || in_array($levelId, $row['level_ids'], true)) {
                    $items[] = ['source' => 'school_holiday', 'id' => $row['id'], 'title' => $row['name'], 'starts_on' => $row['starts_on'], 'ends_on' => $row['ends_on']];
                }
            }
        }
        if ($this->sources->exams($company)) {
            foreach (app(ExamDates::class)->between($company, [$unitId], $from, $to, $levelId) as $row) {
                $items[] = $this->exam($row);
            }
        }

        return $this->sorted($items);
    }

    /** @return array<string, mixed> */
    public function event(Event $event, bool $mayChange, bool $forFamily = false): array
    {
        return [
            'source' => 'event', 'id' => $event->getKey(), 'title' => $event->texts('title'), 'description' => $event->texts('description'),
            'place' => $event->place, 'starts_on' => $event->starts_on->toDateString(), 'ends_on' => $event->ends_on->toDateString(),
            'starts_at' => $event->starts_at, 'ends_at' => $event->ends_at, 'kind' => $event->kind,
            'picture_url' => $this->events->pictureLink($event),
            ...($forFamily ? [] : [
                'unit_id' => $event->unit_id, 'audience' => $event->audience, 'level_ids' => $event->level_ids,
                'show_on_website' => $event->show_on_website, 'version' => $event->version, 'may_change' => $mayChange,
            ]),
        ];
    }

    /** @return array<string, mixed> */
    private function exam(array $row): array
    {
        return [
            'source' => 'exam', 'id' => $row['paper_id'], 'title' => $row['exam'], 'starts_on' => $row['sits_on'], 'ends_on' => $row['sits_on'],
            'starts_at' => $row['starts_at'], 'minutes' => $row['minutes'], 'exam_id' => $row['exam_id'], 'level_id' => $row['level_id'], 'subject_id' => $row['subject_id'],
        ];
    }

    private function checkSpan(CarbonImmutable $from, CarbonImmutable $to): void
    {
        if ($to->lt($from) || $from->diffInDays($to) > self::MAX_DAYS) {
            throw CalendarException::spanTooLong(self::MAX_DAYS);
        }
    }

    /** By first day, then time, holidays before events on the same day. @return list<array<string, mixed>> */
    private function sorted(array $items): array
    {
        $order = ['school_holiday' => 0, 'staff_holiday' => 1, 'exam' => 2, 'event' => 3];
        usort($items, fn (array $a, array $b) => [$a['starts_on'], $order[$a['source']], $a['starts_at'] ?? ''] <=> [$b['starts_on'], $order[$b['source']], $b['starts_at'] ?? '']);

        return $items;
    }
}
