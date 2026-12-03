<?php

namespace Modules\NoCode\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** VB-6d-2: a company's records moved into the app's code module; never changed. Written only by Runtime\MoveToCode. */
#[Fillable(['organization_id', 'app_key', 'app_version', 'counts', 'reason'])]
class Move extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const UPDATED_AT = null;

    protected $table = 'nocode_moves';

    protected function casts(): array
    {
        return ['counts' => 'array', 'app_version' => 'integer'];
    }
}
