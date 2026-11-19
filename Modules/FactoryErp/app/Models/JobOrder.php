<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pieces of an order's stage given to an outside vendor at a rate (job work).
 * Open, closed or cancelled; billed once.
 */
#[Fillable(['organization_id', 'unit_id', 'number', 'order_id', 'stage_id', 'vendor_party_id', 'rate_minor', 'currency', 'rate_per', 'due_on', 'status', 'note', 'cancelled_reason', 'bill_id', 'billed_minor', 'billed_at', 'created_by', 'version'])]
class JobOrder extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const RATE_PER = ['piece', 'dozen'];

    protected $attributes = ['status' => 'open', 'version' => 1];

    protected $table = 'fac_job_orders';

    protected function casts(): array
    {
        return ['rate_minor' => 'integer', 'due_on' => 'immutable_date', 'billed_minor' => 'integer', 'billed_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
