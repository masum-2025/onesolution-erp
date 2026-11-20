<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One carton of a packing list: its number, its own code (label barcode, pack scan), pieces and weights in grams.
 */
#[Fillable(['organization_id', 'packing_list_id', 'carton_no', 'code', 'pieces', 'net_grams', 'gross_grams', 'pallet_no', 'status', 'packed_at', 'packed_by'])]
class PackingCarton extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $attributes = ['status' => 'planned'];

    protected $table = 'fac_packing_cartons';

    protected function casts(): array
    {
        return ['carton_no' => 'integer', 'pieces' => 'integer', 'net_grams' => 'integer', 'gross_grams' => 'integer', 'packed_at' => 'immutable_datetime'];
    }
}
