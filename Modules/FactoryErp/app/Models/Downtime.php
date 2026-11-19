<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Time a line stood still on a day, with its reason. Open (no end yet)
 * while the line is down; the minutes are set when it ends. Voided with a
 * reason, never deleted.
 */
#[Fillable(['organization_id', 'unit_id', 'line_id', 'reason_id', 'worked_on', 'started_at', 'ended_at', 'minutes', 'machine_ref', 'note', 'created_by', 'ended_by', 'voided_at', 'voided_by', 'void_reason', 'op_id', 'version'])]
class Downtime extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $attributes = ['version' => 1];

    protected $table = 'fac_downtimes';

    protected function casts(): array
    {
        return ['worked_on' => 'immutable_date', 'started_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime', 'minutes' => 'integer', 'voided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
