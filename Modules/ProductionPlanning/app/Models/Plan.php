<?php

namespace Modules\ProductionPlanning\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * An order (or part of it) on a line. Its start and end are worked out from
 * the line's capacity, the minutes a piece takes and the learning curve,
 * after the plans before it on the line:
 *
 *   draft -> firm (its start becomes its earliest day; never moved by another plan) -> done
 *   firm -> unfirm -> draft
 *   draft | firm -> cancel (with the reason) -> cancelled
 */
#[Fillable(['organization_id', 'unit_id', 'number', 'line_id', 'order_id', 'style_id', 'quantity', 'smv_milli', 'curve_id', 'curve_steps', 'earliest_on', 'sequence', 'start_on', 'end_on', 'status', 'note', 'cancel_reason', 'created_by', 'firmed_by', 'firmed_at', 'op_id', 'version'])]
class Plan extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'firm', 'done', 'cancelled'];

    /** On the line: take capacity and are worked out again when the line changes. */
    public const ACTIVE = ['draft', 'firm'];

    protected $table = 'pp_plans';

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'smv_milli' => 'integer', 'curve_steps' => 'array', 'earliest_on' => 'immutable_date', 'sequence' => 'integer', 'start_on' => 'immutable_date', 'end_on' => 'immutable_date', 'firmed_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
