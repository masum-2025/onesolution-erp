<?php

namespace Modules\NoCode\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * No-code app errors: a translated message (nocode::nocode.errors.*) that
 * says what to do next, and a stable code.
 */
class NoCodeException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'nocode::nocode.errors.'.$this->errorCode;
    }

    /** Apps are installed by a company (a group, branch or department has none of its own). */
    public static function notCompany(): self
    {
        return new self('not_company', 422);
    }

    public static function appNotOffered(): self
    {
        return new self('app_not_offered', 404);
    }

    public static function notFound(): self
    {
        return new self('install_not_found', 404);
    }

    public static function alreadyInstalled(): self
    {
        return new self('already_installed', 409);
    }

    public static function changedMeanwhile(): self
    {
        return new self('changed_meanwhile', 409);
    }

    public static function upToDate(): self
    {
        return new self('up_to_date', 409);
    }

    /** VB-5b: the app is not installed for this company. */
    public static function notInstalled(): self
    {
        return new self('not_installed', 404);
    }

    /** VB-5b: the company switched the app off (its records are kept). */
    public static function appOff(): self
    {
        return new self('app_off', 403);
    }

    public static function unknownEntity(): self
    {
        return new self('unknown_entity', 404);
    }

    public static function recordNotFound(): self
    {
        return new self('record_not_found', 404);
    }

    /** @param  array<string, mixed>  $current */
    public static function versionConflict(array $current): self
    {
        return new self('version_conflict', 409, extra: ['current' => $current]);
    }

    /** Other records link to it: it stays. */
    public static function inUse(): self
    {
        return new self('in_use', 409);
    }

    /** The company has no currency set (needed by money fields). */
    public static function noCurrency(): self
    {
        return new self('no_currency', 422);
    }

    /** @param  list<string>  $modules */
    public static function needsModules(array $modules): self
    {
        return new self('needs_modules', 422, ['modules' => implode(', ', $modules)], ['modules' => $modules]);
    }
}
