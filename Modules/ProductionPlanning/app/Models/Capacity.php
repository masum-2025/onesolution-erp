<?php

namespace Modules\ProductionPlanning\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A line's people, working minutes a day and efficiency from a day on; the newest row on or before a day wins. */
#[Fillable(['organization_id', 'unit_id', 'line_id', 'effective_from', 'operators', 'minutes_per_day', 'efficiency_bp', 'note', 'updated_by', 'version'])]
class Capacity extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'pp_capacities';

    protected function casts(): array
    {
        return ['effective_from' => 'immutable_date', 'operators' => 'integer', 'minutes_per_day' => 'integer', 'efficiency_bp' => 'integer', 'version' => 'integer'];
    }
}
