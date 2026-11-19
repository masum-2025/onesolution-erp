<?php

namespace Modules\Merchandising\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One order's milestones, counted from its ship and order dates (kept to shift the open ones when the ship date moves). */
#[Fillable(['organization_id', 'unit_id', 'factory_order_id', 'template_id', 'ship_on', 'order_on', 'created_by', 'op_id', 'version'])]
class TnaPlan extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'mer_tna_plans';

    protected function casts(): array
    {
        return ['ship_on' => 'immutable_date', 'order_on' => 'immutable_date', 'version' => 'integer'];
    }
}
