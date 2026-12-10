<?php

namespace App\Platform\Demo\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/** A partner's demo that cannot be chosen or removed (SHOW-5f). */
class DemoException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'demo.errors.'.$this->errorCode;
    }

    /** Only the platform (house partner) makes demos: a partner's own client as a demo would never be billed. */
    public static function houseOnly(): self
    {
        return new self('house_only', 403);
    }

    public static function notFound(): self
    {
        return new self('not_found', 404);
    }

    /** Only a client of the partner (a top organization) can be a demo: its whole tree stops being billed. */
    public static function notTop(): self
    {
        return new self('not_top', 422, [], ['field' => 'organization_id']);
    }

    public static function noSector(): self
    {
        return new self('no_sector', 422, [], ['field' => 'organization_id']);
    }

    public static function notActive(): self
    {
        return new self('not_active', 422, [], ['field' => 'organization_id']);
    }

    public static function taken(string $name): self
    {
        return new self('taken', 409, ['name' => $name], ['field' => 'organization_id']);
    }

    public static function alreadyDemo(): self
    {
        return new self('already_demo', 409, [], ['field' => 'organization_id']);
    }
}
