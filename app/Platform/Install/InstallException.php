<?php

namespace App\Platform\Install;

use RuntimeException;

/**
 * A step that could not finish. The message is a translation key; `field` says
 * which part of the form to point at; `detail` is the server's own words
 * (never a password).
 */
final class InstallException extends RuntimeException
{
    public function __construct(string $key, public readonly string $field = 'install', public readonly ?string $detail = null)
    {
        parent::__construct($key);
    }
}
