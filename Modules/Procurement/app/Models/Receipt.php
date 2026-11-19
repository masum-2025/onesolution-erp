<?php

namespace Modules\Procurement\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One delivery against a purchase order, linked to the Inventory receipt it posted and the bill made from it. */
#[Fillable(['organization_id', 'order_id', 'inventory_document_id', 'grn_number', 'received_on', 'delivery_note', 'value_minor', 'received_by', 'op_id', 'version'])]
class Receipt extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'pro_receipts';

    protected function casts(): array
    {
        return [
            'received_on' => 'immutable_date',
            'value_minor' => 'integer',
            'billed_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
