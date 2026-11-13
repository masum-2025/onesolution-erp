<?php

namespace Modules\EducationLectures\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Lecture errors: a translated message (education_lectures::lectures.errors.*)
 * that says what to do next, and a stable code.
 */
class LectureException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'education_lectures::lectures.errors.'.$this->errorCode;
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

    /** A teacher posts only for a subject they teach in that section. */
    public static function notYourSubject(): self
    {
        return new self('not_your_subject', 403, [], ['field' => 'subject_id']);
    }

    /** The subject is not taught in the section (not in its curriculum). */
    public static function subjectNotInSection(): self
    {
        return new self('subject_not_in_section', 422, [], ['field' => 'subject_id']);
    }

    /** Whoever posted a lecture does not approve it. */
    public static function ownApproval(): self
    {
        return new self('own_approval', 403);
    }

    public static function tooManyFiles(int $max): self
    {
        return new self('too_many_files', 422, ['max' => (string) $max], ['field' => 'file']);
    }

    /** The homework is closed (or withdrawn): it takes no more answers. */
    public static function homeworkClosed(): self
    {
        return new self('homework_closed', 409);
    }

    /** The due day is over and the institution takes no late answers. */
    public static function tooLate(string $dueOn): self
    {
        return new self('too_late', 409, ['date' => $dueOn]);
    }

    /** A checked answer stays as it is (the teacher sends it back to do again first). */
    public static function alreadyChecked(): self
    {
        return new self('already_checked', 409);
    }

    /** The teacher has another live class at that time. */
    public static function teacherBusy(string $title, string $time): self
    {
        return new self('teacher_busy', 409, ['title' => $title, 'time' => $time], ['field' => 'starts']);
    }

    /** The section has another live class at that time. */
    public static function sectionBusy(string $title, string $time): self
    {
        return new self('section_busy', 409, ['title' => $title, 'time' => $time], ['field' => 'starts']);
    }

    /** The joining link opens a little before the class and closes when it ends. */
    public static function joinNotOpen(int $minutes): self
    {
        return new self('join_not_open', 409, ['minutes' => (string) $minutes]);
    }

    /** Attendance of a live class is taken once it has begun. */
    public static function notStarted(): self
    {
        return new self('not_started', 409);
    }

    /** The class is over: it is not changed or cancelled any more. */
    public static function classOver(): self
    {
        return new self('class_over', 409);
    }
}
