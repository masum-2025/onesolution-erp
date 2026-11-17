<?php

namespace Modules\EducationExams\Directory;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\EducationExams\Models\Exam;
use Modules\EducationExams\Models\Paper;
use Modules\EducationExams\Services\ExamOffice;

/**
 * The exams module's public service for calendars: the days papers are sat
 * (the routine), each with its exam, class, subject and time. A draft exam's
 * routine is left out unless asked for (staff planning see it; families do
 * not). Plain arrays only; every lookup names the institution.
 */
class ExamDates
{
    public function __construct(private ExamOffice $office) {}

    /**
     * Papers sat between two days, for exams at these campuses (null: any), optionally one class.
     *
     * @param  list<string>|null  $unitIds
     * @return list<array{exam_id: string, exam: array<string, string>, exam_status: string, paper_id: string, level_id: string, subject_id: string, sits_on: string, starts_at: ?string, minutes: ?int}>
     */
    public function between(Organization $company, ?array $unitIds, CarbonImmutable $from, CarbonImmutable $to, ?string $levelId = null, bool $withDrafts = false): array
    {
        $exams = $this->office->query(Exam::class, $company)
            ->when($unitIds !== null, fn ($query) => $query->whereIn('unit_id', $unitIds))
            ->when(! $withDrafts, fn ($query) => $query->where('status', '!=', 'draft'))
            ->get()->keyBy('id');
        if ($exams->isEmpty()) {
            return [];
        }

        return $this->office->query(Paper::class, $company)->whereIn('exam_id', $exams->keys())
            ->whereNotNull('sits_on')->whereBetween('sits_on', [$from->toDateString(), $to->toDateString()])
            ->when($levelId !== null, fn ($query) => $query->where('level_id', $levelId))
            ->orderBy('sits_on')->orderBy('starts_at')->get()
            ->map(fn (Paper $paper) => [
                'exam_id' => $paper->exam_id, 'exam' => $exams[$paper->exam_id]->texts('name'), 'exam_status' => $exams[$paper->exam_id]->status,
                'paper_id' => $paper->getKey(), 'level_id' => $paper->level_id, 'subject_id' => $paper->subject_id,
                'sits_on' => $paper->sits_on->toDateString(), 'starts_at' => $paper->starts_at, 'minutes' => $paper->minutes,
            ])->values()->all();
    }
}
