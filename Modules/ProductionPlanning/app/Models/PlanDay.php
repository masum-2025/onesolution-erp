<?php

namespace Modules\ProductionPlanning\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** What a plan takes of its line on a day (thousandths of standard minutes) and the pieces it should make. */
#[Fillable(['organization_id', 'plan_id', 'line_id', 'day', 'capacity_milli', 'target'])]
class PlanDay extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public $timestamps = false;

    protected $table = 'pp_plan_days';

    protected function casts(): array
    {
        return ['day' => 'immutable_date', 'capacity_milli' => 'integer', 'target' => 'integer'];
    }
}
