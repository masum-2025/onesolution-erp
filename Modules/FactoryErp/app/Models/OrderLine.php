<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pieces of one variant (variant_key: "M|Navy") in an order.
 */
#[Fillable(['organization_id', 'order_id', 'variant_key', 'quantity'])]
class OrderLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_order_lines';

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }
}
