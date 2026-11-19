<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A cutting layout for an order: length and width in thousandths of the
 * material item's own unit, how well it uses the material, pieces of each
 * variant per ply (MarkerRatio). Retired, never deleted.
 */
#[Fillable(['organization_id', 'unit_id', 'order_id', 'code', 'item_id', 'length_milli', 'width_milli', 'efficiency_bp', 'pieces_per_ply', 'status', 'note', 'created_by', 'version'])]
class Marker extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_markers';

    protected $attributes = ['version' => 1, 'status' => 'active'];

    protected function casts(): array
    {
        return ['length_milli' => 'integer', 'width_milli' => 'integer', 'efficiency_bp' => 'integer', 'pieces_per_ply' => 'integer', 'version' => 'integer'];
    }
}
