<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Goods a dealer sends back (return) or claims as damaged (damage) against one delivery, approved by someone else. */
#[Fillable(['organization_id', 'unit_id', 'number', 'dealer_id', 'delivery_id', 'kind', 'status', 'reason', 'currency', 'value_minor', 'cost_minor', 'credit_note_id', 'journal_id', 'requested_by', 'decided_by', 'decided_at', 'decision_note', 'op_id', 'version'])]
class SalesReturn extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['return', 'damage'];

    public const STATUSES = ['pending', 'approved', 'rejected'];

    protected $attributes = ['version' => 1, 'cost_minor' => 0];

    protected $table = 'ds_returns';

    protected function casts(): array
    {
        return ['value_minor' => 'integer', 'cost_minor' => 'integer', 'decided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
