<?php

namespace Modules\ProductionPlanning\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A day closed, or with other working minutes (short day, overtime, work on a weekly day off), for one line or every line of a unit. */
#[Fillable(['organization_id', 'unit_id', 'line_id', 'day', 'kind', 'minutes', 'note', 'updated_by', 'version'])]
class CalendarDay extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['closed', 'short', 'overtime'];

    protected $table = 'pp_calendar_days';

    protected function casts(): array
    {
        return ['day' => 'immutable_date', 'minutes' => 'integer', 'version' => 'integer'];
    }
}
