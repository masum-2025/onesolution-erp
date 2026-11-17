<?php

namespace Modules\EducationExams\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationExams\Exceptions\ExamException;
use Modules\EducationExams\Http\Controllers\Concerns\FindsExamUnit;
use Modules\EducationExams\Models\Exam;
use Modules\EducationExams\Models\Invigilator;
use Modules\EducationExams\Models\Paper;
use Modules\EducationExams\Models\PaperRoom;
use Modules\EducationExams\Services\AdmitCards;
use Modules\EducationExams\Services\ExamAttendance;
use Modules\EducationExams\Services\ExamOffice;
use Modules\EducationExams\Services\ExamRoutine;

/**
 * EDU-4a: an exam's routine (papers by day and time, rooms, invigilators),
 * exam attendance and admit cards.
 *
 * - The routine is read with education_exams.view and set with .manage
 *   (on an exam set at the unit or below).
 * - Attendance is read and taken by whoever may take it (ExamAttendance:
 *   invigilators, the class teacher, managers); an invigilator finds their
 *   papers at /exams/invigilation.
 * - Admit cards are issued with .manage from an active Education design.
 */
class RoutineController extends Controller
{
    use FindsExamUnit;

    public function __construct(private ExamOffice $office, private ExamRoutine $routine, private ExamAttendance $attendance, private AcademicDirectory $academic) {}

    /** The routine: papers with day, time, rooms and invigilators; rooms and teachers to pick for managers. */
    public function show(Request $request, string $organization, string $exam): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_exams.view', $unit);
        $found = $this->examIn($unit, $company, $exam);
        $papers = $this->office->query(Paper::class, $company)->where('exam_id', $found->getKey())->get()
            ->sortBy(fn (Paper $paper) => [$paper->sits_on?->toDateString() ?? '9999', $paper->starts_at ?? '99:99', $paper->level_id])->values();
        $paperIds = $papers->pluck('id')->all();
        $rooms = $this->routine->roomsOf($company, $paperIds)->groupBy('paper_id');
        $invigilators = $this->routine->invigilatorsOf($company, $paperIds);
        $people = array_values(array_unique(array_merge([], ...array_values($invigilators))));
        $manager = Gate::allows('education_exams.manage', $unit);

        return response()->json(['data' => [
            'exam' => ['id' => $found->getKey(), 'name' => $found->texts('name'), 'status' => $found->status, 'session_id' => $found->session_id,
                'starts_on' => $found->starts_on?->toDateString(), 'ends_on' => $found->ends_on?->toDateString()],
            'papers' => $papers->map(fn (Paper $paper) => [
                ...$paper->only(['id', 'level_id', 'subject_id', 'kind', 'starts_at', 'minutes', 'version']),
                'sits_on' => $paper->sits_on?->toDateString(),
                // A warning, not a block: the day is a holiday for this class.
                'holiday' => $this->routine->holidayOn($company, $found, $paper),
                'rooms' => collect($rooms[$paper->getKey()] ?? [])->map(fn (PaperRoom $room) => [
                    ...$room->only(['id', 'section_id', 'room_id', 'room_name']), 'invigilator_ids' => $invigilators[$room->getKey()] ?? [],
                ])->values(),
            ])->values(),
            'subjects' => $this->academic->subjects($company, $papers->pluck('subject_id')->unique()->values()->all()),
            'sections' => collect($this->academic->sessionSections($company, $found->session_id, $this->unitIds($unit)))
                ->map(fn (array $section) => array_intersect_key($section, array_flip(['id', 'level_id', 'name'])))->values(),
            'invigilators' => $this->academic->teacherNames($company, $people),
            'rooms_from_timetable' => $this->routine->roomsFromTimetable($company),
            'rooms' => $manager ? $this->routine->rooms($company, $this->unitIds($unit)) : [],
            'teachers' => $manager ? $this->academic->teachers($company, $this->unitIds($unit)) : [],
            'can_manage' => $manager,
        ]]);
    }

    /** Sets a paper's rooms and invigilators (replacing those there), with the paper's version read. */
    public function saveRooms(Request $request, string $organization, string $exam, string $paper): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_exams.manage', $unit);
        /** @var Exam $found */
        $found = $this->recordIn(Exam::class, $unit, $company, $exam, 'exam');
        $paperFound = $this->paperOf($company, $found, $paper);
        $data = $request->validate([
            'base_version' => ['required', 'integer'],
            'rooms' => ['present', 'array', 'max:40'],
            'rooms.*' => ['array:section_id,room_id,room_name,invigilator_ids'],
            'rooms.*.section_id' => ['nullable', 'string', 'size:26'],
            'rooms.*.room_id' => ['nullable', 'string', 'size:26'],
            'rooms.*.room_name' => ['nullable', 'string', 'max:60'],
            'rooms.*.invigilator_ids' => ['sometimes', 'array', 'max:10'],
            'rooms.*.invigilator_ids.*' => ['string', 'size:26'],
        ]);
        $rooms = $this->routine->saveRooms($company, $unit, $found, $paperFound, array_values($data['rooms']), (int) $data['base_version'], $request->user());
        $invigilators = $this->routine->invigilatorsOf($company, [$paperFound->getKey()]);

        return response()->json(['data' => [
            'paper_id' => $paperFound->getKey(),
            'version' => (int) $this->office->query(Paper::class, $company)->whereKey($paperFound->getKey())->value('version'),
            'rooms' => $rooms->map(fn (PaperRoom $room) => [...$room->only(['id', 'section_id', 'room_id', 'room_name']), 'invigilator_ids' => $invigilators[$room->getKey()] ?? []])->values(),
        ]]);
    }

    /** The papers a teacher watches from today on, with the sections to take attendance of. */
    public function invigilation(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_exams.take_attendance', $unit);
        $employee = $this->academic->employeeOf($company, $request->user());
        if ($employee === null) {
            return response()->json(['data' => []]);
        }
        $roomIds = $this->office->query(Invigilator::class, $company)->where('employee_id', $employee)->pluck('paper_room_id');
        $rooms = $this->office->query(PaperRoom::class, $company)->whereKey($roomIds)->get();
        $papers = $this->office->query(Paper::class, $company)->whereKey($rooms->pluck('paper_id')->unique()->values())
            ->where('sits_on', '>=', $this->office->today($company)->toDateString())->get()->keyBy('id');
        $exams = $this->office->query(Exam::class, $company)->whereKey($papers->pluck('exam_id')->unique()->values())
            ->whereIn('unit_id', $this->examUnitIds($unit))->whereIn('status', ['draft', 'marking'])->get()->keyBy('id');
        $subjects = $this->academic->subjects($company, $papers->pluck('subject_id')->unique()->values()->all());

        return response()->json(['data' => $rooms->filter(fn (PaperRoom $room) => isset($papers[$room->paper_id], $exams[$papers[$room->paper_id]->exam_id]))
            ->map(function (PaperRoom $room) use ($papers, $exams, $subjects, $company, $unit) {
                $paper = $papers[$room->paper_id];
                $sections = $room->section_id !== null ? [$room->section_id]
                    : collect($this->academic->sessionSections($company, $exams[$paper->exam_id]->session_id, $this->unitIds($unit)))->where('level_id', $paper->level_id)->pluck('id')->all();

                return [
                    'exam' => ['id' => $paper->exam_id, 'name' => $exams[$paper->exam_id]->texts('name')],
                    'paper' => [...$paper->only(['id', 'level_id', 'starts_at', 'minutes']), 'sits_on' => $paper->sits_on?->toDateString(),
                        'subject' => array_intersect_key($subjects[$paper->subject_id] ?? [], array_flip(['id', 'code', 'name']))],
                    'room' => $room->room_name,
                    'section_ids' => array_values($sections),
                ];
            })->sortBy(fn (array $row) => [$row['paper']['sits_on'], $row['paper']['starts_at']])->values()]);
    }

    /** A section's attendance of a paper. */
    public function sittings(Request $request, string $organization, string $exam, string $paper): JsonResponse
    {
        [$unit, $company, $found, $paperFound, $section] = $this->attendanceTarget($request, $organization, $exam, $paper);
        if (! Gate::allows('education_exams.view', $unit) && ! $this->attendance->mayTake($company, $unit, $paperFound, $section, $request->user())) {
            throw ExamException::notYourPaper();
        }

        return response()->json(['data' => [
            'paper_id' => $paperFound->getKey(), 'section_id' => $section,
            'can_take' => in_array($found->status, ['draft', 'marking'], true) && $this->attendance->mayTake($company, $unit, $paperFound, $section, $request->user()),
            'students' => $this->attendance->register($company, $found, $paperFound, $section),
        ]]);
    }

    /** Takes attendance: [{student_id, present, base_version?}] with an op id (sent again: no change). */
    public function saveSittings(Request $request, string $organization, string $exam, string $paper): JsonResponse
    {
        [$unit, $company, $found, $paperFound, $section] = $this->attendanceTarget($request, $organization, $exam, $paper);
        $data = $request->validate([
            'op_id' => ['required', 'string', 'max:36'],
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*' => ['array:student_id,present,base_version'],
            'rows.*.student_id' => ['required', 'string', 'size:26', 'distinct'],
            'rows.*.present' => ['required', 'boolean'],
            'rows.*.base_version' => ['nullable', 'integer'],
        ]);
        $result = $this->attendance->save($company, $unit, $found, $paperFound, $section, array_values($data['rows']), $data['op_id'], $request->user());

        return response()->json(['data' => [
            ...$result,
            'students' => $this->attendance->register($company, $found, $paperFound, $section),
        ]]);
    }

    /** What admit cards need: the active designs and the exam's sections. */
    public function admitCards(string $organization, string $exam): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('education_exams.manage', $unit);
        $found = $this->examIn($unit, $company, $exam);

        return response()->json(['data' => [
            'designs' => app(AdmitCards::class)->designs($company),
            'sections' => collect($this->academic->sessionSections($company, $found->session_id, $this->unitIds($unit)))
                ->map(fn (array $section) => array_intersect_key($section, array_flip(['id', 'level_id', 'name', 'students'])))->values(),
        ]]);
    }

    /** Issues a section's admit cards (or some students'); owing students are held by rule. */
    public function issueAdmitCards(Request $request, string $organization, string $exam): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        if ($unit->type === OrganizationType::Group) {
            throw ExamException::notCompanyUnit();
        }
        Gate::authorize('education_exams.manage', $unit);
        $found = $this->examIn($unit, $company, $exam);
        $data = $request->validate([
            'template_id' => ['required', 'string', 'size:26'],
            'section_id' => ['required', 'string', 'size:26'],
            'student_ids' => ['nullable', 'array', 'min:1', 'max:500'], 'student_ids.*' => ['string', 'size:26', 'distinct'],
            'replace' => ['sometimes', 'boolean'],
            'op_id' => ['nullable', 'string', 'max:36'],
        ]);
        $result = app(AdmitCards::class)->issue($company, $unit, $found, $data['template_id'], $data['section_id'], $data['student_ids'] ?? null,
            (bool) ($data['replace'] ?? false), $data['op_id'] ?? null, $request->user());

        return response()->json(['data' => $result], 201);
    }

    /**
     * @return array{0: Organization, 1: Organization, 2: Exam, 3: Paper, 4: string}
     */
    private function attendanceTarget(Request $request, string $organization, string $exam, string $paper): array
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->examIn($unit, $company, $exam);
        $paperFound = $this->paperOf($company, $found, $paper);
        $section = (string) $request->validate(['section_id' => ['required', 'string', 'size:26']])['section_id'];
        $record = $this->academic->section($company, $section);
        if ($record === null || $record['level_id'] !== $paperFound->level_id || $record['session_id'] !== $found->session_id || ! in_array($record['unit_id'], $this->unitIds($unit), true)) {
            throw ExamException::notFound('section');
        }

        return [$unit, $company, $found, $paperFound, $section];
    }

    private function paperOf(Organization $company, Exam $exam, string $id): Paper
    {
        return $this->office->query(Paper::class, $company)->where('exam_id', $exam->getKey())->whereKey($id)->first() ?? throw ExamException::notFound('paper');
    }
}
