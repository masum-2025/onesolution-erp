<?php

namespace App\Platform\Branding\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

class BrandingException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'branding.errors.'.$this->errorCode;
    }

    public static function notAllowed(): self
    {
        return new self('not_allowed', 403);
    }

    public static function forbidden(): self
    {
        return new self('forbidden', 403);
    }

    /** A group has no papers of its own: one of its companies is chosen. */
    public static function notCompany(): self
    {
        return new self('not_company', 422);
    }

    public static function profileForbidden(): self
    {
        return new self('profile_forbidden', 403);
    }

    public static function versionConflict(int $current): self
    {
        return new self('version_conflict', 409, [], ['current_version' => $current]);
    }

    public static function contrast(string $problem): self
    {
        return new self("contrast_{$problem}", 422, [], ['field' => 'primary_color']);
    }

    public static function badImage(): self
    {
        return new self('bad_image', 422, [], ['field' => 'file']);
    }
}
