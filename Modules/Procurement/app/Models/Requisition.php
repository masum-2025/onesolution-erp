<?php

namespace Modules\Procurement\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * What a branch or department asks to buy:
 *
 *   draft -> submit -> submitted -> approve -> approved   (rule procurement.requisition_approval on)
 *   draft -> submit -> approved                           (rule off)
 *   submitted -> reject -> rejected
 *   approved -> (every line on approved orders) -> ordered
 *   approved | ordered -> close;  draft | submitted | approved -> cancel
 */
#[Fillable(['organization_id', 'unit_id', 'number', 'status', 'needed_by', 'purpose', 'source_module', 'source_type', 'source_id', 'requested_by', 'op_id', 'version'])]
class Requisition extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'submitted', 'approved', 'rejected', 'ordered', 'closed', 'cancelled'];

    protected $table = 'pro_requisitions';

    protected function casts(): array
    {
        return [
            'needed_by' => 'immutable_date',
            'approved_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
