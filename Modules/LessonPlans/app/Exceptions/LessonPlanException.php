<?php

namespace Modules\LessonPlans\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Lesson plan errors: a translated message (lesson_plans::lesson_plans.errors.*)
 * that says what to do next, and a stable code.
 */
class LessonPlanException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'lesson_plans::lesson_plans.errors.'.$this->errorCode;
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

    /** A teacher plans only a subject they teach in that section (and changes its syllabus only when the rule lets them). */
    public static function notYourSubject(): self
    {
        return new self('not_your_subject', 403, [], ['field' => 'subject_id']);
    }

    /** The subject is not taught in that class by the curriculum of the session. */
    public static function notInCurriculum(): self
    {
        return new self('not_in_curriculum', 422, [], ['field' => 'subject_id']);
    }

    /** A syllabus for that session, class and subject exists already. */
    public static function syllabusExists(string $id): self
    {
        return new self('syllabus_exists', 409, [], ['id' => $id]);
    }

    /** Something already taught in a section is never deleted (it is the class's record). */
    public static function taught(): self
    {
        return new self('taught', 409);
    }

    /** The day taught cannot be after today at the institution. */
    public static function futureDay(): self
    {
        return new self('future_day', 422, [], ['field' => 'done_on']);
    }

    /** The link is not a lecture or homework of this section and subject (or lectures are off). */
    public static function badLink(): self
    {
        return new self('bad_link', 422);
    }

    /** Families do not see lesson plans here (rule lesson_plans.share_with_families). */
    public static function notShared(): self
    {
        return new self('not_shared', 403);
    }

    public static function badFile(): self
    {
        return new self('bad_file', 422, [], ['field' => 'file']);
    }
}
