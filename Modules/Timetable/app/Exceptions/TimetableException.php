<?php

namespace Modules\Timetable\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Routine errors: a translated message (timetable::timetable.errors.*) that
 * says what to do next, and a stable code.
 */
class TimetableException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'timetable::timetable.errors.'.$this->errorCode;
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

    /** The section already has a routine (open it instead). */
    public static function alreadyExists(string $id): self
    {
        return new self('already_exists', 409, extra: ['timetable_id' => $id]);
    }

    /**
     * The class cannot go there: each clash named (teacher, room, section, day full).
     *
     * @param  list<array<string, mixed>>  $clashes
     */
    public static function clashes(array $clashes): self
    {
        return new self('clash', 422, ['first' => (string) ($clashes[0]['message'] ?? '')], ['clashes' => $clashes]);
    }

    public static function invalid(string $code, string $field, array $replace = []): self
    {
        return new self($code, 422, $replace, ['field' => $field]);
    }

    /** Something still uses it (switch it off instead). */
    public static function inUse(string $what): self
    {
        return new self("{$what}_in_use", 409);
    }
}
