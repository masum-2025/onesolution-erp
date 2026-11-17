<?php

namespace Modules\EducationExams\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationExams\Exceptions\ExamException;
use Modules\EducationExams\Models\Exam;
use Modules\EducationExams\Models\Invigilator;
use Modules\EducationExams\Models\Paper;
use Modules\EducationExams\Models\PaperRoom;
use Modules\StudentAttendance\Directory\SchoolHolidays;
use Modules\Timetable\Directory\RoomDirectory;

/**
 * The exam routine (EDU-4a): each paper's day, start and length (on the
 * paper), the rooms it is sat in (a section or the whole class each) and
 * who watches each room. Checks that stop a bad routine:
 *
 * - a class never sits two papers at once, except two papers that are both
 *   elective or optional (students sit one of them);
 * - an invigilator is never in two rooms at once, in any exam;
 * - a room holds one paper at a time, unless rule
 *   education_exams.room_can_be_shared (several classes in one hall).
 *
 * Rooms come from Timetable when it is on (RoomDirectory), else are named by hand.
 */
class ExamRoutine
{
    public function __construct(
        private ExamOffice $office,
        private AcademicDirectory $academic,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private ModuleResolver $modules,
        private AuditLogger $audit,
    ) {}

    /**
     * The holiday a paper's day falls on for its class at the exam's campus
     * (EDU-10: read from Student attendance's holidays when it is on), else null.
     *
     * @return array<string, string>|null
     */
    public function holidayOn(Organization $company, Exam $exam, Paper $paper): ?array
    {
        if ($paper->sits_on === null || ! class_exists(SchoolHolidays::class) || ! $this->modules->isEnabled('student_attendance', $company)) {
            return null;
        }

        return app(SchoolHolidays::class)->on($company, $exam->unit_id, $paper->level_id, $paper->sits_on);
    }

    /** Whether Timetable's rooms can be picked here. */
    public function roomsFromTimetable(Organization $company): bool
    {
        return class_exists(RoomDirectory::class) && $this->modules->isEnabled('timetable', $company);
    }

    /**
     * The rooms to pick from (Timetable on), else an empty list.
     *
     * @param  list<string>  $unitIds
     * @return list<array<string, mixed>>
     */
    public function rooms(Organization $company, array $unitIds): array
    {
        return $this->roomsFromTimetable($company) ? app(RoomDirectory::class)->rooms($company, $unitIds) : [];
    }

    /** A class sitting another paper at the same time refuses the paper (both elective or optional: allowed). */
    public function assertClassFree(Organization $company, Exam $exam, Paper $paper): void
    {
        if ($paper->sits_on === null || $paper->starts_at === null) {
            return;
        }
        $sessionExams = $this->office->query(Exam::class, $company)->where('session_id', $exam->session_id)->select('id');
        $others = $this->office->query(Paper::class, $company)->whereIn('exam_id', $sessionExams)->where('level_id', $paper->level_id)
            ->where('sits_on', $paper->sits_on->toDateString())->whereNotNull('starts_at')
            ->when($paper->exists, fn ($query) => $query->whereKeyNot($paper->getKey()))->get();
        foreach ($others as $other) {
            if (! $this->overlaps($paper, $other) || ($paper->kind !== 'compulsory' && $other->kind !== 'compulsory')) {
                continue;
            }
            throw ExamException::classClash($this->subjectName($company, $other), $other->starts_at);
        }
    }

    /**
     * Sets a paper's rooms: [{section_id?, room_id?, room_name?, invigilator_ids[]}],
     * replacing those there. Needs the paper's day and start.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return Collection<int, PaperRoom>
     */
    public function saveRooms(Organization $company, Organization $unit, Exam $exam, Paper $paper, array $rows, int $baseVersion, User $actor): Collection
    {
        return $this->office->transaction($company, function () use ($company, $unit, $exam, $paper, $rows, $baseVersion, $actor) {
            /** @var Paper $paper */
            $paper = $this->office->query(Paper::class, $company)->whereKey($paper->getKey())->lockForUpdate()->firstOrFail();
            if ($paper->version !== $baseVersion) {
                throw ExamException::versionConflict(['version' => $paper->version]);
            }
            if ($exam->status === 'published') {
                throw ExamException::wrongStatus($exam->status);
            }
            if ($rows !== [] && ($paper->sits_on === null || $paper->starts_at === null)) {
                throw ExamException::routineTimeMissing();
            }
            $rows = $this->cleanRows($company, $exam, $paper, $rows);
            $this->assertRoomsFree($company, $unit, $paper, $rows);

            $old = $this->roomsOf($company, [$paper->getKey()])->map(fn (PaperRoom $room) => $room->only(['section_id', 'room_name']))->values()->all();
            $this->office->query(Invigilator::class, $company)->where('paper_id', $paper->getKey())->delete();
            $this->office->query(PaperRoom::class, $company)->where('paper_id', $paper->getKey())->delete();
            foreach ($rows as $index => $row) {
                $room = new PaperRoom;
                $room->fill([
                    'organization_id' => $company->getKey(), 'exam_id' => $exam->getKey(), 'paper_id' => $paper->getKey(), 'section_id' => $row['section_id'],
                    'room_id' => $row['room_id'], 'room_name' => $row['room_name'], 'sort_order' => $index,
                ])->save();
                foreach ($row['invigilator_ids'] as $employee) {
                    (new Invigilator)->fill(['organization_id' => $company->getKey(), 'paper_room_id' => $room->getKey(), 'paper_id' => $paper->getKey(), 'employee_id' => $employee])->save();
                }
            }
            $paper->forceFill(['version' => $paper->version + 1])->save();
            $this->audit->record('education_exams.rooms_saved', $paper, old: ['rooms' => $old],
                new: ['rooms' => array_map(fn (array $row) => ['section_id' => $row['section_id'], 'room_name' => $row['room_name'], 'invigilators' => count($row['invigilator_ids'])], $rows)],
                actor: $actor, organizationId: $company->getKey());

            return $this->roomsOf($company, [$paper->getKey()]);
        });
    }

    /**
     * A paper's day or time changed: its rooms and invigilators must still be free.
     */
    public function assertPaperRoomsFree(Organization $company, Organization $unit, Paper $paper): void
    {
        $rooms = $this->roomsOf($company, [$paper->getKey()]);
        if ($rooms->isEmpty()) {
            return;
        }
        $invigilators = $this->office->query(Invigilator::class, $company)->where('paper_id', $paper->getKey())->get()->groupBy('paper_room_id');
        $this->assertRoomsFree($company, $unit, $paper, $rooms->map(fn (PaperRoom $room) => [
            'section_id' => $room->section_id, 'room_id' => $room->room_id, 'room_name' => $room->room_name,
            'invigilator_ids' => collect($invigilators[$room->getKey()] ?? [])->pluck('employee_id')->all(),
        ])->all());
    }

    /**
     * @param  list<string>  $paperIds
     * @return Collection<int, PaperRoom>
     */
    public function roomsOf(Organization $company, array $paperIds): Collection
    {
        return $this->office->query(PaperRoom::class, $company)->whereIn('paper_id', $paperIds)->orderBy('sort_order')->get();
    }

    /**
     * Invigilators of rooms, by room id.
     *
     * @param  list<string>  $paperIds
     * @return array<string, list<string>>
     */
    public function invigilatorsOf(Organization $company, array $paperIds): array
    {
        return $this->office->query(Invigilator::class, $company)->whereIn('paper_id', $paperIds)->orderBy('created_at')->get()
            ->groupBy('paper_room_id')->map(fn (Collection $rows) => $rows->pluck('employee_id')->all())->all();
    }

    /** Minutes after midnight of "HH:MM". */
    public static function minuteOf(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));

        return $hours * 60 + $minutes;
    }

    private function overlaps(Paper $one, Paper $two): bool
    {
        $start = self::minuteOf((string) $one->starts_at);
        $otherStart = self::minuteOf((string) $two->starts_at);
        if ($start === $otherStart) {
            return true;
        }

        return $start < $otherStart + (int) $two->minutes && $otherStart < $start + (int) $one->minutes;
    }

    /**
     * Checks rows against each other and the papers sat at the same time.
     *
     * @param  list<array{section_id: ?string, room_id: ?string, room_name: string, invigilator_ids: list<string>}>  $rows
     */
    private function assertRoomsFree(Organization $company, Organization $unit, Paper $paper, array $rows): void
    {
        $key = fn (array|PaperRoom $room) => $room['room_id'] ?? 'name:'.mb_strtolower(trim((string) $room['room_name']));
        $seen = [];
        $people = [];
        foreach ($rows as $row) {
            foreach ($row['invigilator_ids'] as $employee) {
                if (isset($people[$employee]) && $people[$employee] !== $key($row)) {
                    throw ExamException::invigilatorClash($this->teacherName($company, $employee), $this->subjectName($company, $paper), (string) $paper->starts_at);
                }
                $people[$employee] = $key($row);
            }
            $seen[$key($row)] = true;
        }
        if ($rows === [] || $paper->sits_on === null || $paper->starts_at === null) {
            return;
        }

        $shared = (bool) $this->rules->get('education_exams.room_can_be_shared', $this->contexts->forOrganization($unit));
        $others = $this->office->query(Paper::class, $company)->whereKeyNot($paper->getKey())->where('sits_on', $paper->sits_on->toDateString())->whereNotNull('starts_at')->get()
            ->filter(fn (Paper $other) => $this->overlaps($paper, $other))->keyBy('id');
        if ($others->isEmpty()) {
            return;
        }
        $otherRooms = $this->roomsOf($company, $others->keys()->all())->keyBy('id');
        foreach ($this->office->query(Invigilator::class, $company)->whereIn('paper_id', $others->keys())->whereIn('employee_id', array_keys($people))->get() as $busy) {
            $other = $others[$busy->paper_id];
            throw ExamException::invigilatorClash($this->teacherName($company, $busy->employee_id), $this->subjectName($company, $other), (string) $other->starts_at);
        }
        if (! $shared) {
            foreach ($otherRooms as $room) {
                if (isset($seen[$key($room)])) {
                    $other = $others[$room->paper_id];
                    throw ExamException::roomClash($room->room_name, $this->subjectName($company, $other), (string) $other->starts_at);
                }
            }
        }
    }

    /**
     * Rows checked and named: sections of the paper's class, Timetable rooms
     * of the institution (named from Timetable) or a name, invigilators who are teachers.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{section_id: ?string, room_id: ?string, room_name: string, invigilator_ids: list<string>}>
     */
    private function cleanRows(Organization $company, Exam $exam, Paper $paper, array $rows): array
    {
        $unit = Organization::query()->findOrFail($exam->unit_id);
        $sections = collect($this->academic->sessionSections($company, $exam->session_id, $this->office->subtreeIds($unit)))->where('level_id', $paper->level_id)->keyBy('id');
        $roomIds = array_values(array_filter(array_column($rows, 'room_id')));
        $rooms = $roomIds === [] ? [] : ($this->roomsFromTimetable($company) ? app(RoomDirectory::class)->find($company, $roomIds) : []);
        $employees = array_values(array_unique(array_merge(...array_map(fn (array $row) => (array) ($row['invigilator_ids'] ?? []), $rows ?: [[]]))));
        $teachers = $employees === [] ? [] : $this->academic->teacherNames($company, $employees);

        $clean = [];
        foreach ($rows as $row) {
            $section = $row['section_id'] ?? null;
            if ($section !== null && ! isset($sections[$section])) {
                throw ExamException::notFound('section');
            }
            $roomId = $row['room_id'] ?? null;
            if ($roomId !== null && ! isset($rooms[$roomId])) {
                throw ExamException::notFound('room');
            }
            $name = $roomId !== null ? $rooms[$roomId]['name'] : trim((string) ($row['room_name'] ?? ''));
            if ($name === '') {
                throw ExamException::roomMissing();
            }
            $invigilators = array_values(array_unique((array) ($row['invigilator_ids'] ?? [])));
            foreach ($invigilators as $employee) {
                if (! isset($teachers[$employee])) {
                    throw ExamException::notFound('teacher');
                }
            }
            $clean[] = ['section_id' => $section, 'room_id' => $roomId, 'room_name' => mb_substr($name, 0, 60), 'invigilator_ids' => $invigilators];
        }

        return $clean;
    }

    private function subjectName(Organization $company, Paper $paper): string
    {
        $subject = $this->academic->subjects($company, [$paper->subject_id])[$paper->subject_id] ?? null;
        $names = (array) ($subject['name'] ?? []);

        return (string) ($names[app()->getLocale()] ?? $names['en'] ?? reset($names) ?: ($subject['code'] ?? ''));
    }

    private function teacherName(Organization $company, string $employeeId): string
    {
        return (string) ($this->academic->teacherNames($company, [$employeeId])[$employeeId] ?? '');
    }
}
