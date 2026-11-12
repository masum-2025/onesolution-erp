<?php

namespace App\Platform\Support;

/**
 * A free phone field (mobile or landline, optional): one check for every form
 * (EB-9). The browser shows core.words.phone_hint next to it. Strict mobile
 * numbers for logins use Identity's PhoneNumber instead.
 */
final class FreePhone
{
    /** "+880 1712-345678", "(02) 9123456": a leading +, then digits, spaces, brackets or dashes. */
    public const PATTERN = '/^\+?[0-9 ()-]{5,30}$/';

    /**
     * @return list<string>
     */
    public static function rules(): array
    {
        return ['nullable', 'string', 'max:30', 'regex:'.self::PATTERN];
    }

    /** Bangla digits typed in the field read as 0-9 before the check; anything not text stays as it is. */
    public static function read(mixed $value): mixed
    {
        return is_string($value) ? Digits::latin($value) : $value;
    }
}
