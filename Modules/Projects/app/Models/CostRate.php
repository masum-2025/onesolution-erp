<?php

namespace Modules\Projects\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * What one hour of a person costs the company (PJ-7), from a day on. Typed
 * by who bills projects, never read from salaries; pay data, so only
 * projects.bill and payroll.view see it.
 */
#[Fillable(['organization_id', 'user_id', 'valid_from', 'rate_minor', 'currency', 'created_by', 'version'])]
class CostRate extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'prj_cost_rates';

    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_date',
            'rate_minor' => 'integer',
            'version' => 'integer',
        ];
    }
}
