<?php

namespace Modules\Library\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Who may borrow: a student, a staff member or someone else. */
#[Fillable(['organization_id', 'type', 'person_id', 'card_seq', 'card_no', 'name', 'phone', 'email', 'is_active', 'expires_on', 'created_by', 'version'])]
class Member extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'library_members';

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['card_seq' => 'integer', 'is_active' => 'boolean', 'expires_on' => 'date', 'version' => 'integer'];
    }
}
