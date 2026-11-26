<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A change of a dealer's credit terms or hold, as asked and as decided. */
#[Fillable(['organization_id', 'unit_id', 'dealer_id', 'kind', 'old_limit_minor', 'new_limit_minor', 'old_credit_days', 'new_credit_days', 'currency', 'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note', 'op_id', 'version'])]
class CreditRequest extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['terms', 'hold', 'release'];

    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    protected $attributes = ['version' => 1];

    protected $table = 'ds_credit_requests';

    protected function casts(): array
    {
        return ['old_limit_minor' => 'integer', 'new_limit_minor' => 'integer', 'old_credit_days' => 'integer', 'new_credit_days' => 'integer', 'decided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
