<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A roll (or sheet) spread in a lay: roll number, shade, width, material
 * used, plies, the end bit left. Plies follow each other in position order.
 */
#[Fillable(['organization_id', 'cutting_id', 'order_id', 'item_id', 'position', 'roll_no', 'shade', 'width_milli', 'used_milli', 'plies', 'end_bit_milli'])]
class LayRoll extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_lay_rolls';

    protected function casts(): array
    {
        return ['position' => 'integer', 'width_milli' => 'integer', 'used_milli' => 'integer', 'plies' => 'integer', 'end_bit_milli' => 'integer'];
    }
}
