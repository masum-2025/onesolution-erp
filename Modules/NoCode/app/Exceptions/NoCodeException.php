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

    /** @param  list<string>  $modules */
    public static function needsModules(array $modules): self
    {
        return new self('needs_modules', 422, ['modules' => implode(', ', $modules)], ['modules' => $modules]);
    }
}
