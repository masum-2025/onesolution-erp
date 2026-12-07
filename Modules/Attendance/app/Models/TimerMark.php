<?php

namespace Modules\Attendance\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** A tap on the timer as it happened (UTC). Never changed, except that where it was made is forgotten in time. */
#[Fillable([
    'organization_id', 'employee_id', 'timer_id', 'step', 'marked_at', 'source', 'op_id',
    'latitude_micro', 'longitude_micro', 'accuracy_m', 'distance_m', 'location_id', 'place_id', 'place_name', 'created_by',
])]
class TimerMark extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STEPS = ['in', 'break', 'resume', 'out'];

    protected $table = 'att_timer_marks';

    protected static function booted(): void
    {
        static::updating(function (TimerMark $mark) {
            if (array_diff(array_keys($mark->getDirty()), ['latitude_micro', 'longitude_micro', 'updated_at']) !== []) {
                throw new LogicException('Timer marks never change; review the timer instead.');
            }
        });
        static::deleting(fn () => throw new LogicException('Timer marks are never deleted.'));
    }

    protected function casts(): array
    {
        return [
            'marked_at' => 'immutable_datetime', 'latitude_micro' => 'integer', 'longitude_micro' => 'integer',
            'accuracy_m' => 'integer', 'distance_m' => 'integer',
        ];
    }
}
