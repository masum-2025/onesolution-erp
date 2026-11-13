<?php

namespace Modules\EducationExams\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationExams\Exceptions\ExamException;
use Modules\EducationExams\Models\Exam;
use Modules\EducationExams\Models\Invigilator;
use Modules\EducationExams\Models\Mark;
use Modules\EducationExams\Models\MarkSheet;
use Modules\EducationExams\Models\Paper;
use Modules\EducationExams\Models\PaperPart;
use Modules\EducationExams\Models\PaperRoom;
use Modules\EducationExams\Models\Sitting;

/**
 * Exam attendance (EDU-4a): who sat a paper, a section at a time.
 *
 * - Taken by an invigilator of a room of that paper (for that section or
 *   the whole class) or the section's class teacher, with
 *   education_exams.take_attendance; people who manage exams take any.
 * - On a phone, offline-safe: a save sent again with the same op id
 *   changes nothing; a row sent with an older version than the one stored
 *   is not applied and comes back as a conflict.
 * - An absent student gets "absent" in every part of the paper's mark
 *   sheet while it is open; marked present again, those absences are
 *   cleared for the teacher to enter marks. Once the sheet is handed in,
 *   attendance no longer changes (a correction does).
 * - With rule education_exams.marks_only_for_present, no marks are entered
 *   for a student marked absent (MarkSheets asks absentStudents()).
 */
class ExamAttendance
{
    public function __construct(
        private ExamOffice $office,
        private AcademicDirectory $academic,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    public function mayTake(Organization $company, Organization $unit, Paper $paper, string $sectionId, User $user): bool
    {
        if (Gate::forUser($user)->allows('education_exams.manage', $unit)) {
            return true;
        }
        if (! Gate::forUser($user)->allows('education_exams.take_attendance', $unit)) {
            return false;
        }
        $employee = $this->academic->employeeOf($company, $user);
        if ($employee === null) {
            return false;
        }
        $rooms = $this->office->query(PaperRoom::class, $company)->where('paper_id', $paper->getKey())
            ->where(fn ($query) => $query->whereNull('section_id')->orWhere('section_id', $sectionId))->select('id');
        if ($this->office->query(Invigilator::class, $company)->whereIn('paper_room_id', $rooms)->where('employee_id', $employee)->exists()) {
            return true;
        }

        return ($this->academic->section($company, $sectionId)['class_teacher_id'] ?? null) === $employee;
    }

    /**
     * The section's students (by roll, then name) with whether each sat the paper (null: not taken yet).
     *
     * @return list<array<string, mixed>>
     */
    public function register(Organization $company, Exam $exam, Paper $paper, string $sectionId): array
    {
        $sittings = $this->office->query(Sitting::class, $company)->where('paper_id', $paper->getKey())->where('section_id', $sectionId)->get()->keyBy('student_id');
        $students = $this->academic->sectionStudents($company, $sectionId);
        $rolls = $this->academic->rollNumbers($company, $exam->session_id, array_column($students, 'id'));

        return collect($students)->map(function (array $student) use ($sittings, $rolls) {
            $sitting = $sittings[$student['id']] ?? null;

            return [
                ...array_intersect_key($student, array_flip(['id', 'code', 'name', 'name_local'])),
                'roll' => $rolls[$student['id']] ?? null,
                'present' => $sitting?->present, 'version' => $sitting?->version,
            ];
        })->sortBy(fn (array $row) => [$row['roll'] === null ? 1 : 0, str_pad((string) $row['roll'], 10, '0', STR_PAD_LEFT), $row['name']])->values()->all();
    }

    /**
     * Saves who sat: [{student_id, present, base_version?}].
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{saved: int, conflicts: list<array{student_id: string, present: bool, version: int}>}
     */
    public function save(Organization $company, Organization $unit, Exam $exam, Paper $paper, string $sectionId, array $rows, string $opId, User $actor): array
    {
        if (! in_array($exam->status, ['draft', 'marking'], true)) {
            throw ExamException::wrongStatus($exam->status);
        }
        if (! $this->mayTake($company, $unit, $paper, $sectionId, $actor)) {
            throw ExamException::notYourPaper();
        }
        $students = collect($this->academic->sectionStudents($company, $sectionId))->keyBy('id');

        return $this->office->transaction($company, function () use ($company, $exam, $paper, $sectionId, $rows, $opId, $actor, $students) {
            $sittings = $this->office->query(Sitting::class, $company)->where('paper_id', $paper->getKey())->lockForUpdate()->get()->keyBy('student_id');
            $sheet = $this->office->query(MarkSheet::class, $company)->where('paper_id', $paper->getKey())->where('section_id', $sectionId)->lockForUpdate()->first();
            $saved = 0;
            $conflicts = [];
            $changed = [];
            foreach ($rows as $row) {
                $studentId = (string) $row['student_id'];
                if (! $students->has($studentId)) {
                    throw ExamException::studentNotInSection();
                }
                $op = mb_substr("{$opId}:{$studentId}", 0, 64);
                $sitting = $sittings[$studentId] ?? null;
                if ($sitting !== null && $sitting->op_id === $op) {
                    continue;
                }
                $present = (bool) $row['present'];
                if ($sitting !== null && isset($row['base_version']) && (int) $row['base_version'] !== $sitting->version) {
                    $conflicts[] = ['student_id' => $studentId, 'present' => $sitting->present, 'version' => $sitting->version];

                    continue;
                }
                if ($sitting !== null && $sitting->present === $present) {
                    continue;
                }
                if ($sheet !== null && ! in_array($sheet->status, ['open', 'returned'], true)) {
                    throw ExamException::sheetHandedIn();
                }
                $sitting ??= new Sitting(['organization_id' => $company->getKey(), 'exam_id' => $exam->getKey(), 'paper_id' => $paper->getKey(), 'student_id' => $studentId, 'version' => 0]);
                $sitting->fill(['section_id' => $sectionId, 'present' => $present, 'marked_by' => $actor->getKey(), 'op_id' => $op]);
                $sitting->version++;
                $sitting->save();
                $changed[$studentId] = $present;
                $saved++;
            }
            if ($sheet !== null && $changed !== []) {
                $this->applyToSheet($company, $sheet, $changed, $actor);
            }
            if ($saved > 0) {
                $this->audit->record('education_exams.attendance_saved', $paper, new: [
                    'section_id' => $sectionId, 'present' => count(array_filter($changed)), 'absent' => count($changed) - count(array_filter($changed)),
                ], actor: $actor, organizationId: $company->getKey());
            }

            return ['saved' => $saved, 'conflicts' => $conflicts];
        });
    }

    /**
     * Puts attendance on an open sheet: absent in every part, or a cleared
     * absence for a student marked present again. Without $changed: everyone recorded absent.
     *
     * @param  array<string, bool>|null  $changed  student id => present
     */
    public function applyToSheet(Organization $company, MarkSheet $sheet, ?array $changed = null, ?User $actor = null): void
    {
        if (! in_array($sheet->status, ['open', 'returned'], true)) {
            return;
        }
        $changed ??= $this->office->query(Sitting::class, $company)->where('paper_id', $sheet->paper_id)->where('section_id', $sheet->section_id)
            ->where('present', false)->pluck('present', 'student_id')->map(fn ($present) => (bool) $present)->all();
        if ($changed === []) {
            return;
        }
        $parts = $this->office->query(PaperPart::class, $company)->where('paper_id', $sheet->paper_id)->pluck('id');
        $marks = $this->office->query(Mark::class, $company)->where('sheet_id', $sheet->getKey())->whereIn('student_id', array_keys($changed))->get()
            ->groupBy('student_id');
        foreach ($changed as $studentId => $present) {
            $mine = collect($marks[$studentId] ?? [])->keyBy('part_id');
            if ($present) {
                $mine->where('absent', true)->each(fn (Mark $mark) => $mark->delete());

                continue;
            }
            foreach ($parts as $partId) {
                $mark = $mine->get($partId);
                ($mark ?? new Mark)->fill([
                    'organization_id' => $company->getKey(), 'sheet_id' => $sheet->getKey(), 'paper_id' => $sheet->paper_id, 'part_id' => $partId,
                    'student_id' => $studentId, 'marks_centi' => null, 'absent' => true, 'entered_by' => $actor?->getKey() ?? $mark?->entered_by,
                ])->save();
            }
        }
        $sheet->forceFill(['version' => $sheet->version + 1])->save();
    }

    /**
     * Students recorded absent from a paper in a section, when rule
     * education_exams.marks_only_for_present holds there.
     *
     * @return Collection<int, string>
     */
    public function absentStudents(Organization $company, MarkSheet $sheet): Collection
    {
        $unit = Organization::query()->find($sheet->unit_id) ?? $company;
        if (! $this->rules->get('education_exams.marks_only_for_present', $this->contexts->forOrganization($unit))) {
            return collect();
        }

        return $this->office->query(Sitting::class, $company)->where('paper_id', $sheet->paper_id)->where('section_id', $sheet->section_id)
            ->where('present', false)->pluck('student_id');
    }
}
