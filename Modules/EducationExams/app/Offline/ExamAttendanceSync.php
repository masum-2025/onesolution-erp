<?php

namespace Modules\EducationExams\Offline;

use App\Platform\Offline\Contracts\SyncableRecords;
use App\Platform\Offline\SyncOperation;
use App\Platform\Offline\SyncResult;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationExams\Models\Exam;
use Modules\EducationExams\Models\Invigilator;
use Modules\EducationExams\Models\Paper;
use Modules\EducationExams\Models\PaperRoom;
use Modules\EducationExams\Services\ExamAttendance;
use Modules\EducationExams\Services\ExamOffice;

/**
 * Exam attendance taken in the hall without a network (kind
 * education_exams.sittings; not money). The phone keeps who sat a paper
 * in a section and sends it when back online; the same op id counts once.
 * Checked again as if just saved: a student someone marked meanwhile comes
 * back as a conflict (never overwritten), a sheet already handed in is refused.
 *
 * The phone keeps only what taking needs: the papers the person watches
 * from today on, with the sections' students (names and rolls). No phones,
 * no guardians.
 */
class ExamAttendanceSync implements SyncableRecords
{
    public function __construct(private ExamOffice $office, private ExamAttendance $attendance, private AcademicDirectory $academic) {}

    public function key(): string
    {
        return 'education_exams.sittings';
    }

    public function isMoney(): bool
    {
        return false;
    }

    public function permission(string $action): string
    {
        return 'education_exams.take_attendance';
    }

    public function rules(): array
    {
        return ['education_exams.marks_only_for_present'];
    }

    public function apply(SyncOperation $operation): SyncResult
    {
        if ($operation->action !== SyncOperation::CREATE) {
            return SyncResult::rejected('create_only');
        }
        $validator = Validator::make($operation->data, [
            'exam_id' => ['required', 'string', 'size:26'],
            'paper_id' => ['required', 'string', 'size:26'],
            'section_id' => ['required', 'string', 'size:26'],
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*' => ['array:student_id,present,base_version'],
            'rows.*.student_id' => ['required', 'string', 'size:26', 'distinct'],
            'rows.*.present' => ['required', 'boolean'],
            'rows.*.base_version' => ['nullable', 'integer'],
        ]);
        if ($validator->fails()) {
            return SyncResult::rejected('invalid', $validator->errors()->toArray());
        }
        $data = $validator->validated();
        $unit = $operation->organization;
        try {
            $company = $this->office->companyOf($unit);
            $exam = $this->office->query(Exam::class, $company)->whereKey($data['exam_id'])
                ->whereIn('unit_id', [...$this->office->subtreeIds($unit), ...array_map('strval', $unit->ancestorIds())])->first();
            $paper = $exam === null ? null : $this->office->query(Paper::class, $company)->where('exam_id', $exam->getKey())->whereKey($data['paper_id'])->first();
            $section = $this->academic->section($company, $data['section_id']);
            if ($paper === null || $section === null || $section['level_id'] !== $paper->level_id || ! in_array($section['unit_id'], $this->office->subtreeIds($unit), true)) {
                return SyncResult::rejected('paper_not_found');
            }
            $result = $this->attendance->save($company, $unit, $exam, $paper, $data['section_id'], array_values($data['rows']), $operation->opId, $operation->user);
        } catch (TenancyException $exception) {
            return SyncResult::rejected($exception->errorCode());
        }
        if ($result['conflicts'] !== []) {
            return SyncResult::conflict($paper->getKey(), 0, ['conflicts' => $result['conflicts']]);
        }

        return SyncResult::applied($paper->getKey(), 1);
    }

    /** The papers the person watches from today on, each with its sections' students. */
    public function changes(Organization $organization, ?CarbonImmutable $since, int $limit): array
    {
        $user = request()->user();
        $company = $this->office->companyOf($organization);
        $employee = $user === null ? null : $this->academic->employeeOf($company, $user);
        if ($employee === null) {
            return ['records' => [], 'deleted' => []];
        }
        $rooms = $this->office->query(PaperRoom::class, $company)
            ->whereIn('id', $this->office->query(Invigilator::class, $company)->where('employee_id', $employee)->select('paper_room_id'))->get();
        $papers = $this->office->query(Paper::class, $company)->whereKey($rooms->pluck('paper_id')->unique()->values())
            ->where('sits_on', '>=', $this->office->today($company)->toDateString())->orderBy('sits_on')->limit($limit)->get();
        $exams = $this->office->query(Exam::class, $company)->whereKey($papers->pluck('exam_id')->unique()->values())->whereIn('status', ['draft', 'marking'])->get()->keyBy('id');
        $units = $this->office->subtreeIds($organization);
        $subjects = $this->academic->subjects($company, $papers->pluck('subject_id')->unique()->values()->all());

        $records = [];
        foreach ($papers as $paper) {
            $exam = $exams[$paper->exam_id] ?? null;
            if ($exam === null) {
                continue;
            }
            $mine = $rooms->where('paper_id', $paper->getKey());
            $sections = collect($this->academic->sessionSections($company, $exam->session_id, $units))->where('level_id', $paper->level_id)
                ->when(! $mine->contains(fn (PaperRoom $room) => $room->section_id === null), fn ($all) => $all->whereIn('id', $mine->pluck('section_id')->all()));
            $records[] = [
                'id' => $paper->getKey(), 'type' => 'paper', 'exam_id' => $exam->getKey(), 'exam' => $exam->texts('name'),
                'subject' => $subjects[$paper->subject_id]['name'] ?? [], 'sits_on' => $paper->sits_on?->toDateString(), 'starts_at' => $paper->starts_at,
                'rooms' => $mine->pluck('room_name')->unique()->values()->all(),
                'sections' => $sections->map(fn (array $section) => [
                    'id' => $section['id'], 'name' => $section['name'],
                    'students' => array_map(fn (array $row) => array_intersect_key($row, array_flip(['id', 'name', 'name_local', 'roll', 'present', 'version'])),
                        $this->attendance->register($company, $exam, $paper, $section['id'])),
                ])->values()->all(),
            ];
        }

        return ['records' => $records, 'deleted' => []];
    }
}
