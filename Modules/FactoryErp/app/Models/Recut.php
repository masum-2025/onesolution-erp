<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Damaged pieces of a bundle cut again, with the reason. They replace
 * pieces; the order's cut count stays the same.
 */
#[Fillable(['organization_id', 'bundle_id', 'order_id', 'quantity', 'reason', 'cut_on', 'created_by', 'op_id'])]
class Recut extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_recuts';

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'cut_on' => 'immutable_date'];
    }
}
