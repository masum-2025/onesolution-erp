<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A commission plan worked out for a finished period, and its approval. */
#[Fillable(['organization_id', 'unit_id', 'plan_id', 'number', 'basis', 'period_from', 'period_to', 'currency', 'total_minor', 'status', 'created_by', 'submitted_by', 'approved_by', 'approved_at', 'status_reason', 'open_key', 'op_id', 'version'])]
class CommissionRun extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'pending', 'approved', 'rejected'];

    protected $attributes = ['version' => 1];

    protected $table = 'ts_commission_runs';

    protected function casts(): array
    {
        return ['period_from' => 'immutable_date', 'period_to' => 'immutable_date', 'total_minor' => 'integer', 'approved_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
