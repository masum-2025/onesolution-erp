<?php

namespace Modules\DealerNetwork\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A staff member looking after a territory and everything below it. */
#[Fillable(['organization_id', 'user_id', 'territory_id', 'assigned_by'])]
class Assignment extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'dn_assignments';

    protected function casts(): array
    {
        return [];
    }
}
