<?php

namespace Modules\Procurement\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A line of a request for quotation. */
#[Fillable(['organization_id', 'rfq_id', 'line_no', 'item_id', 'requisition_line_id', 'quantity_milli'])]
class RfqLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public $timestamps = false;

    protected $table = 'pro_rfq_lines';

    protected function casts(): array
    {
        return [
            'quantity_milli' => 'integer',
        ];
    }
}
