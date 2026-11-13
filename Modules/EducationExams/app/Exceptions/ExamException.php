<?php

namespace Modules\EducationExams\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Exam errors: a translated message (education_exams::exams.errors.*) that
 * says what to do next, and a stable code.
 */
class ExamException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'education_exams::exams.errors.'.$this->errorCode;
    }

    public static function notCompanyUnit(): self
    {
        return new self('not_company_unit', 422);
    }

    public static function notFound(string $what): self
    {
        return new self("{$what}_not_found", 404);
    }

    public static function versionConflict(array $current): self
    {
        return new self('version_conflict', 409, extra: ['current' => $current]);
    }

    public static function wrongStatus(string $status): self
    {
        return new self('wrong_status', 409, ['status' => $status]);
    }

    /** A grading scheme needs a band from 0 % and no two bands from the same percentage. */
    public static function bandsIncomplete(): self
    {
        return new self('bands_incomplete', 422, extra: ['field' => 'bands']);
    }

    /** The parts of a paper add up to its full marks. */
    public static function partsMismatch(string $full): self
    {
        return new self('parts_mismatch', 422, ['full' => $full], ['field' => 'parts']);
    }

    /** An exam opens for marks with at least one paper. */
    public static function noPapers(): self
    {
        return new self('no_papers', 422);
    }

    /** A paper with marks keeps its marks layout. */
    public static function paperHasMarks(): self
    {
        return new self('paper_has_marks', 409);
    }

    /** Marks above a part's full marks. */
    public static function marksTooHigh(string $part, string $full): self
    {
        return new self('marks_too_high', 422, ['part' => $part, 'full' => $full], ['field' => 'marks']);
    }

    /** Only someone entering this sheet, the section's class teacher or an exam manager. */
    public static function notYourSheet(): self
    {
        return new self('not_your_sheet', 403);
    }

    /** Whoever handed marks in does not approve them. */
    public static function ownApproval(): self
    {
        return new self('own_approval', 403);
    }

    /** A sheet is handed in with every student marked or absent. */
    public static function sheetIncomplete(int $missing): self
    {
        return new self('sheet_incomplete', 422, ['count' => (string) $missing], ['missing' => $missing]);
    }

    /** Marks are entered while the exam takes them. */
    public static function examNotMarking(): self
    {
        return new self('exam_not_marking', 409);
    }

    public static function studentNotInSection(): self
    {
        return new self('student_not_in_section', 422, extra: ['field' => 'student_id']);
    }

    /** Results are published when every mark sheet is approved. */
    public static function sheetsNotApproved(int $count): self
    {
        return new self('sheets_not_approved', 409, ['count' => (string) $count], ['waiting' => $count]);
    }

    /** A combination's exam weights add up to 100 %. */
    public static function weightsNotWhole(): self
    {
        return new self('weights_not_whole', 422, extra: ['field' => 'exams']);
    }

    /** A combination is published once all its exams are. */
    public static function examsNotPublished(int $count): self
    {
        return new self('exams_not_published', 409, ['count' => (string) $count]);
    }

    /** The class already has a paper of this subject in the exam. */
    public static function paperExists(): self
    {
        return new self('paper_exists', 422, extra: ['field' => 'subject_id']);
    }

    /** Too many report cards at once: print a section at a time. */
    public static function tooManyCards(int $max): self
    {
        return new self('too_many_cards', 422, ['max' => (string) $max]);
    }

    /** The family may not see this result now (fees owed, rule education_exams.withhold_results_with_dues). */
    public static function resultHeld(): self
    {
        return new self('result_held', 403);
    }

    /** EDU-4a: the class sits another paper then (both elective or optional is allowed). */
    public static function classClash(string $subject, string $time): self
    {
        return new self('class_clash', 422, ['subject' => $subject, 'time' => $time], ['field' => 'starts_at']);
    }

    /** An invigilator is in another room at that time. */
    public static function invigilatorClash(string $name, string $subject, string $time): self
    {
        return new self('invigilator_clash', 422, ['name' => $name, 'subject' => $subject, 'time' => $time]);
    }

    /** The room holds another paper then (rule education_exams.room_can_be_shared off). */
    public static function roomClash(string $room, string $subject, string $time): self
    {
        return new self('room_clash', 422, ['room' => $room, 'subject' => $subject, 'time' => $time]);
    }

    public static function routineTimeMissing(): self
    {
        return new self('routine_time_missing', 422);
    }

    public static function roomMissing(): self
    {
        return new self('room_missing', 422);
    }

    public static function routineNotSet(): self
    {
        return new self('routine_not_set', 422);
    }

    public static function notYourPaper(): self
    {
        return new self('not_your_paper', 403);
    }

    /** Attendance of a sheet already handed in does not change (a correction does). */
    public static function sheetHandedIn(): self
    {
        return new self('sheet_handed_in', 409);
    }

    /** Marks for a student marked absent from the paper (rule education_exams.marks_only_for_present). */
    public static function absentFromPaper(string $name): self
    {
        return new self('absent_from_paper', 422, ['name' => $name]);
    }
}
