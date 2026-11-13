<?php

namespace Modules\OnlineExam\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Online exam errors: a translated message (online_exam::exams.errors.*)
 * that says what to do next, and a stable code.
 */
class OnlineExamException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'online_exam::exams.errors.'.$this->errorCode;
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

    /** A teacher writes questions and tests only for a subject they teach in that class. */
    public static function notYourSubject(): self
    {
        return new self('not_your_subject', 403, [], ['field' => 'subject_id']);
    }

    /** A question used by a test is switched off, never changed in what it asks or deleted. */
    public static function questionInUse(): self
    {
        return new self('question_in_use', 409);
    }

    /** A test needs questions (and the bank enough of each difficulty for drawing) before it is published. */
    public static function notEnoughQuestions(string $difficulty, int $need, int $have): self
    {
        return new self('not_enough_questions', 422, ['difficulty' => $difficulty, 'need' => (string) $need, 'have' => (string) $have]);
    }

    public static function noQuestions(): self
    {
        return new self('no_questions', 422);
    }

    /** The test is not open now (before it opens or after it closes). */
    public static function notOpen(): self
    {
        return new self('not_open', 409);
    }

    public static function noAttemptsLeft(int $max): self
    {
        return new self('no_attempts_left', 409, ['max' => (string) $max]);
    }

    /** The time is over: the answer came after the due time and the grace seconds. */
    public static function timeOver(): self
    {
        return new self('time_over', 409);
    }

    /** The test was opened on another device; this one stops saving. */
    public static function sessionMoved(): self
    {
        return new self('session_moved', 409);
    }

    /** Only the student themselves takes a test; a guardian reads results. */
    public static function studentOnly(): self
    {
        return new self('student_only', 403);
    }

    public static function marksTooHigh(string $max): self
    {
        return new self('marks_too_high', 422, ['max' => $max], ['field' => 'marks']);
    }

    /** Linking to an exam paper needs the exams module on and a part taking marks. */
    public static function examsUnavailable(): self
    {
        return new self('exams_unavailable', 409);
    }

    /** Some attempts still wait for a teacher's marks. */
    public static function marksPending(int $count): self
    {
        return new self('marks_pending', 409, ['count' => (string) $count]);
    }

    /** An instruction a test uses is switched off instead. */
    public static function instructionInUse(): self
    {
        return new self('instruction_in_use', 409);
    }

    public static function badImage(): self
    {
        return new self('bad_image', 422, [], ['field' => 'image']);
    }
}
