<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pieces of one variant (variant_key: "M|Navy") in a carton.
 */
#[Fillable(['organization_id', 'packing_list_id', 'carton_id', 'variant_key', 'pieces'])]
class PackingCartonLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_packing_carton_lines';

    protected function casts(): array
    {
        return ['pieces' => 'integer'];
    }
}
