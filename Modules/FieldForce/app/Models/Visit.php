<?php

namespace Modules\FieldForce\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One visit of a sales representative to a dealer or outlet (times in UTC). */
#[Fillable([
    'organization_id', 'unit_id', 'employee_id', 'user_id', 'timer_id', 'dealer_id', 'territory_id', 'open_for', 'work_date', 'started_at', 'ended_at',
    'outcome', 'note', 'place_check', 'is_short', 'latitude_micro', 'longitude_micro', 'accuracy_m', 'distance_m', 'source', 'start_op_id', 'finish_op_id', 'version',
])]
class Visit extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const ORDER = 'order';

    public const CLOSED = 'closed';

    public const OUTCOMES = [self::ORDER, 'no_order', self::CLOSED];

    public const MATCHED = 'matched';

    public const FAR = 'far';

    /** The outlet has no saved point to compare with. */
    public const UNMATCHED = 'unmatched';

    public const NO_LOCATION = 'no_location';

    public const VAGUE = 'vague';

    protected $table = 'ff_visits';

    protected $attributes = ['is_short' => false, 'version' => 1];

    protected function casts(): array
    {
        return [
            'work_date' => 'immutable_date', 'started_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime', 'is_short' => 'boolean',
            'latitude_micro' => 'integer', 'longitude_micro' => 'integer', 'accuracy_m' => 'integer', 'distance_m' => 'integer', 'version' => 'integer',
        ];
    }
}
