<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A roll looked at in a 4-point inspection: its size, points, points per 100
 * square yards or metres (×100) and whether it passed.
 */
#[Fillable(['organization_id', 'inspection_id', 'item_id', 'position', 'roll_no', 'shade', 'width_milli', 'length_milli', 'points', 'points_per_100_bp', 'result'])]
class IncomingRoll extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_incoming_rolls';

    protected function casts(): array
    {
        return ['position' => 'integer', 'width_milli' => 'integer', 'length_milli' => 'integer', 'points' => 'integer', 'points_per_100_bp' => 'integer'];
    }
}
