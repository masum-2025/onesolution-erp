<?php

namespace Modules\Procurement\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A line of a purchase order: ordered, received and rejected so far. */
#[Fillable(['organization_id', 'order_id', 'line_no', 'item_id', 'requisition_line_id', 'quantity_milli', 'unit_price_minor', 'received_milli', 'rejected_milli', 'note'])]
class OrderLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public $timestamps = false;

    protected $table = 'pro_order_lines';

    protected function casts(): array
    {
        return [
            'quantity_milli' => 'integer',
            'unit_price_minor' => 'integer',
            'received_milli' => 'integer',
            'rejected_milli' => 'integer',
        ];
    }
}
