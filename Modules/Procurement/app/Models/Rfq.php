<?php

namespace Modules\Procurement\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A request for quotation: open while suppliers' quotes come in, then one
 * quote is awarded (a draft purchase order) or it is cancelled.
 */
#[Fillable(['organization_id', 'unit_id', 'number', 'status', 'requisition_id', 'due_date', 'note', 'created_by', 'version'])]
class Rfq extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['open', 'awarded', 'cancelled'];

    protected $table = 'pro_rfqs';

    protected function casts(): array
    {
        return [
            'due_date' => 'immutable_date',
            'version' => 'integer',
        ];
    }
}
