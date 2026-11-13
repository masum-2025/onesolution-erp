<?php

namespace Modules\OnlineExam\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\EducationExams\Directory\MarkEntry;
use Modules\OnlineExam\Exceptions\OnlineExamException;
use Modules\OnlineExam\Models\Attempt;
use Modules\OnlineExam\Models\OnlineTest;

/**
 * A test's marks into an exam paper part (EducationExams, through its
 * public MarkEntry service, so the marksheet's own rules apply): each
 * student's counted try (rule online_exam.attempt_counts), scaled to the
 * part's full marks. Students with no try are left blank. Only when the
 * exams module is on; every try must be marked first. Audited.
 */
class ExamLink
{
    public function __construct(
        private Place $place,
        private Attempts $attempts,
        private ModuleResolver $modules,
        private AuditLogger $audit,
    ) {}

    public function available(Organization $company): bool
    {
        return class_exists(MarkEntry::class) && $this->modules->isEnabled('education_exams', $company);
    }

    /** @return list<array<string, mixed>> Parts of this subject's papers taking marks now. */
    public function parts(Organization $company, OnlineTest $test): array
    {
        return $this->available($company) ? app(MarkEntry::class)->openParts($company, $test->session_id, $test->level_id, $test->subject_id) : [];
    }

    /** @return int How many students' marks were entered. */
    public function send(Organization $company, OnlineTest $test, string $partId, User $actor): int
    {
        if (! in_array($partId, array_column($this->parts($company, $test), 'id'), true)) {
            throw OnlineExamException::examsUnavailable();
        }
        $tries = $this->place->query(Attempt::class, $company)->where('test_id', $test->getKey())->get();
        $waiting = $tries->whereIn('status', ['in_progress', 'marking'])->count();
        if ($waiting > 0) {
            throw OnlineExamException::marksPending($waiting);
        }
        $full = (int) app(MarkEntry::class)->partFullMarks($company, $partId);
        $marks = [];
        foreach ($tries->groupBy('student_id') as $studentId => $rows) {
            $counted = $this->attempts->counted($company, $test, $rows);
            if ($counted !== null && $counted->full_centi > 0) {
                $marks[$studentId] = intdiv($counted->score_centi * $full * 2 + $counted->full_centi, $counted->full_centi * 2);
            }
        }
        $entered = app(MarkEntry::class)->enter($company, $partId, $marks, $actor);
        $test->forceFill(['exam_part_id' => $partId, 'sent_to_paper_at' => CarbonImmutable::now()])->save();
        $this->audit->record('online_exam.sent_to_paper', $test, new: ['part_id' => $partId, 'students' => $entered], actor: $actor, organizationId: $company->getKey());

        return $entered;
    }
}
