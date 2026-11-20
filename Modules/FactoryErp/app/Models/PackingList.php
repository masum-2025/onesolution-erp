<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * An order's packing list (solid, ratio or assorted): draft → confirmed → shipped, or cancelled; never deleted.
 */
#[Fillable(['organization_id', 'unit_id', 'order_id', 'number', 'method', 'carton_type_id', 'net_grams_each', 'status', 'shipment_id', 'cartons', 'pieces',
    'net_grams', 'gross_grams', 'volume_cm3', 'note', 'created_by', 'confirmed_at', 'confirmed_by', 'cancel_reason', 'op_id', 'version'])]
class PackingList extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const METHODS = ['solid', 'ratio', 'assorted'];

    public const STATUSES = ['draft', 'confirmed', 'shipped', 'cancelled'];

    protected $attributes = ['status' => 'draft', 'version' => 1];

    protected $table = 'fac_packing_lists';

    protected function casts(): array
    {
        return [
            'net_grams_each' => 'integer', 'cartons' => 'integer', 'pieces' => 'integer', 'net_grams' => 'integer', 'gross_grams' => 'integer', 'volume_cm3' => 'integer',
            'confirmed_at' => 'immutable_datetime', 'version' => 'integer',
        ];
    }
}
