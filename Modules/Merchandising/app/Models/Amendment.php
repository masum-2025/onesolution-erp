<?php

namespace Modules\Merchandising\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A buyer's change to an order (ship date, price, PO number, pieces), with
 * the reason and the old and new values:
 *
 *   pending -> approve -> applied | reject -> rejected   (rule merchandising.amendment_approval on)
 *   applied at once                                     (rule off)
 */
#[Fillable(['organization_id', 'unit_id', 'factory_order_id', 'sequence', 'order_version', 'changes', 'reason', 'status', 'requested_by', 'op_id', 'version'])]
class Amendment extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['pending', 'applied', 'rejected'];

    protected $table = 'mer_amendments';

    protected function casts(): array
    {
        return ['changes' => 'array', 'sequence' => 'integer', 'order_version' => 'integer', 'decided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
