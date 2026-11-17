<?php

namespace Modules\Calendar\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Calendar errors: a translated message (calendar::calendar.errors.*) that
 * says what to do next, and a stable code.
 */
class CalendarException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'calendar::calendar.errors.'.$this->errorCode;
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

    /** Students' or staff holidays need their module on (Student attendance, Attendance). */
    public static function holidaysOff(string $target): self
    {
        return new self('holidays_off', 422, ['target' => $target], ['field' => 'targets']);
    }

    /** The span asked is too long to show at once. */
    public static function spanTooLong(int $days): self
    {
        return new self('span_too_long', 422, ['days' => (string) $days], ['field' => 'to']);
    }

    /** No public holiday list for that country and year yet. */
    public static function noPublicList(string $country, int $year): self
    {
        return new self('no_public_list', 404, ['country' => $country, 'year' => (string) $year]);
    }

    public static function badPicture(): self
    {
        return new self('bad_picture', 422, [], ['field' => 'picture']);
    }
}
