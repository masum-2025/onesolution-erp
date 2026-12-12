<?php

namespace Modules\Procurement\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A purchase order to one supplier, for one warehouse:
 *
 *   draft -> submit -> approved                    (worth no more than procurement.po_approval_above)
 *   draft -> submit -> submitted -> approve        (above: someone else, never the buyer)
 *   submitted -> reject -> draft (with the reason)
 *   approved -> send -> sent -> receive -> partly_received -> received
 *   partly_received -> close (the rest is not coming);  draft | submitted | approved | sent -> cancel
 */
#[Fillable(['organization_id', 'unit_id', 'number', 'status', 'party_id', 'warehouse_id', 'currency_code', 'order_date', 'expected_date', 'terms', 'total_minor', 'quote_id', 'created_by', 'op_id', 'version', 'project_id'])]
class Order extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'submitted', 'approved', 'sent', 'partly_received', 'received', 'closed', 'cancelled'];

    /** Goods may come in. */
    public const RECEIVABLE = ['approved', 'sent', 'partly_received'];

    protected $table = 'pro_orders';

    protected function casts(): array
    {
        return [
            'order_date' => 'immutable_date',
            'expected_date' => 'immutable_date',
            'total_minor' => 'integer',
            'approved_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
