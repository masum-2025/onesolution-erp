<?php

namespace Modules\NoCode\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** An approval decision on a no-code record (VB-5b-2); never changed. Written only by Runtime\Steps. */
#[Fillable(['organization_id', 'app_key', 'entity', 'record_id', 'step', 'outcome', 'from_status', 'to_status', 'note', 'decided_by'])]
class Decision extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const UPDATED_AT = null;

    protected $table = 'nocode_decisions';
}
