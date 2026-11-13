<?php

namespace Modules\Notices\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One person a notice went to: by login (on their board) and/or a masked
 * phone or mail; values are the fields filled in for them.
 */
#[Fillable(['organization_id', 'notice_id', 'user_id', 'subject_type', 'subject_id', 'name', 'kind', 'sms_to', 'mail_to', 'values', 'on_board'])]
class Recipient extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'notice_recipients';

    protected function casts(): array
    {
        return ['values' => 'array', 'on_board' => 'boolean', 'read_at' => 'immutable_datetime', 'acknowledged_at' => 'immutable_datetime'];
    }
}
