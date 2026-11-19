<?php

namespace Modules\ProductDev\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A sample the buyer asked for, one round:
 *
 *   requested -> start -> in_work -> send -> sent -> approve -> approved
 *                                                  -> reject (the buyer's comment) -> rejected -> next-round: round + 1, requested
 *   requested | in_work -> cancel (with the reason) -> cancelled
 */
#[Fillable(['organization_id', 'unit_id', 'number', 'round', 'previous_id', 'style_id', 'buyer_id', 'sample_type_id', 'tech_pack_id', 'quantity', 'variant_key', 'requested_on', 'due_on', 'courier_ref', 'status', 'owner_id', 'note', 'created_by', 'op_id', 'version'])]
class Sample extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['requested', 'in_work', 'sent', 'approved', 'rejected', 'cancelled'];

    /** Still to be made or sent: counted for due dates. */
    public const OPEN = ['requested', 'in_work'];

    protected $table = 'pd_samples';

    protected function casts(): array
    {
        return ['round' => 'integer', 'quantity' => 'integer', 'requested_on' => 'immutable_date', 'due_on' => 'immutable_date', 'sent_on' => 'immutable_date', 'decided_on' => 'immutable_date', 'version' => 'integer'];
    }
}
