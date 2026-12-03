<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A dealer's primary order to the company: from one warehouse, sent, confirmed (maybe after credit approval), delivered. */
#[Fillable(['organization_id', 'unit_id', 'number', 'dealer_id', 'warehouse_id', 'currency', 'order_on', 'status', 'total_minor', 'schemes', 'credit_result', 'credit_short_minor', 'note', 'created_by', 'submitted_by', 'submitted_at', 'approved_by', 'approved_at', 'status_reason', 'op_id', 'version'])]
class Order extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'pending_approval', 'confirmed', 'partly_delivered', 'delivered', 'rejected', 'cancelled'];

    /** Orders still owed goods: they count against the dealer's credit. */
    public const OPEN = ['pending_approval', 'confirmed', 'partly_delivered'];

    protected $attributes = ['version' => 1, 'total_minor' => 0, 'credit_short_minor' => 0];

    protected $table = 'ds_orders';

    protected function casts(): array
    {
        return ['order_on' => 'immutable_date', 'submitted_at' => 'immutable_datetime', 'approved_at' => 'immutable_datetime',
            'total_minor' => 'integer', 'schemes' => 'array', 'credit_short_minor' => 'integer', 'version' => 'integer'];
    }
}
