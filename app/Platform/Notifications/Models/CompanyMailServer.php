<?php

namespace App\Platform\Notifications\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A company's own SMTP server (MAIL-CO). Used for the company's notices once
 * a test mail went through; the password is encrypted and never shown.
 */
#[Table('company_mail_servers')]
#[Fillable(['host', 'port', 'encryption', 'username', 'password', 'from_address', 'from_name', 'reply_to'])]
#[Hidden(['password'])]
class CompanyMailServer extends Model
{
    use HasUlids;

    public const UNTESTED = 'untested';

    public const ACTIVE = 'active';

    public const FAILING = 'failing';

    public const ENCRYPTIONS = ['ssl', 'starttls'];

    public const PORTS = [25, 465, 587, 2525];

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'port' => 'integer',
            'version' => 'integer',
            'tested_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /** Sends through it: a test went through once (a failing one is tried again each time). */
    public function inUse(): bool
    {
        return $this->tested_at !== null && $this->status !== self::UNTESTED;
    }
}
