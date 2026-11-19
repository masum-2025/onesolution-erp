<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * How many defects of one kind an incoming inspection found (per roll and
 * with their points for 4-point).
 */
#[Fillable(['organization_id', 'inspection_id', 'roll_id', 'defect_type_id', 'count', 'points'])]
class IncomingDefect extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_incoming_defects';

    protected function casts(): array
    {
        return ['count' => 'integer', 'points' => 'integer'];
    }
}
