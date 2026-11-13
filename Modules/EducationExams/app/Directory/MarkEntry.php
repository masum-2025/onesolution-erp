<?php

namespace Modules\EducationExams\Directory;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationExams\Models\Exam;
use Modules\EducationExams\Models\MarkSheet;
use Modules\EducationExams\Models\Paper;
use Modules\EducationExams\Models\PaperPart;
use Modules\EducationExams\Services\ExamOffice;
use Modules\EducationExams\Services\MarkSheets;

/**
 * The exams module's public service for marks that come from elsewhere
 * (an online test): the paper parts that are taking marks now, and entering
 * marks into a part, section by section, through the marksheets' own checks
 * (sheet open, exam in marking, who may enter, full marks, absentees).
 * Plain arrays only; every lookup names the institution.
 */
class MarkEntry
{
    public function __construct(private ExamOffice $office, private MarkSheets $sheets, private AcademicDirectory $academic) {}

    /**
     * Parts of a subject's papers for a class in exams of a session that are in marking.
     *
     * @return list<array{id: string, exam_id: string, exam: array<string, string>, code: string, name: array<string, string>, full_marks_centi: int}>
     */
    public function openParts(Organization $company, string $sessionId, string $levelId, string $subjectId): array
    {
        $exams = $this->office->query(Exam::class, $company)->where('session_id', $sessionId)->where('status', 'marking')->get()->keyBy('id');
        $papers = $this->office->query(Paper::class, $company)->whereIn('exam_id', $exams->keys())->where('level_id', $levelId)->where('subject_id', $subjectId)->get()->keyBy('id');

        return $this->office->query(PaperPart::class, $company)->whereIn('paper_id', $papers->keys())->orderBy('sort_order')->get()
            ->map(fn (PaperPart $part) => [
                'id' => $part->getKey(), 'exam_id' => $papers[$part->paper_id]->exam_id, 'exam' => $exams[$papers[$part->paper_id]->exam_id]->texts('name'),
                'code' => $part->code, 'name' => $part->texts('name'), 'full_marks_centi' => $part->full_marks_centi,
            ])->values()->all();
    }

    /** A part's full marks (hundredths), null when it is not a part of this institution. */
    public function partFullMarks(Organization $company, string $partId): ?int
    {
        return $this->office->query(PaperPart::class, $company)->whereKey($partId)->value('full_marks_centi');
    }

    /**
     * Enter marks (hundredths) for students into one part; each section's
     * sheet goes through MarkSheets::save, so its rules and errors apply.
     * Students not sitting in a sheet's section are left out.
     *
     * @param  array<string, int>  $marks  student id => marks
     * @return int How many marks were entered.
     */
    public function enter(Organization $company, string $partId, array $marks, User $actor): int
    {
        $part = $this->office->query(PaperPart::class, $company)->whereKey($partId)->firstOrFail();
        $entered = 0;
        foreach ($this->office->query(MarkSheet::class, $company)->where('paper_id', $part->paper_id)->get() as $sheet) {
            $students = array_column($this->academic->sectionStudents($company, $sheet->section_id), 'id');
            $rows = [];
            foreach (array_intersect_key($marks, array_flip($students)) as $studentId => $value) {
                $rows[] = ['student_id' => $studentId, 'part_id' => $partId, 'marks_centi' => $value, 'absent' => false];
            }
            if ($rows !== []) {
                $this->sheets->save($company, $sheet, $rows, $actor);
                $entered += count($rows);
            }
        }

        return $entered;
    }
}
