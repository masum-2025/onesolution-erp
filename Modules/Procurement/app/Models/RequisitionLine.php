<?php

namespace Modules\Procurement\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A line of a requisition: what is asked for and how much is on orders already. */
#[Fillable(['organization_id', 'requisition_id', 'line_no', 'item_id', 'quantity_milli', 'est_unit_cost_minor', 'ordered_milli', 'note'])]
class RequisitionLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public $timestamps = false;

    protected $table = 'pro_requisition_lines';

    protected function casts(): array
    {
        return [
            'quantity_milli' => 'integer',
            'est_unit_cost_minor' => 'integer',
            'ordered_milli' => 'integer',
        ];
    }
}
