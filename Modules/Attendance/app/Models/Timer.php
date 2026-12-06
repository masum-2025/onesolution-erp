<?php

namespace Modules\Attendance\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One stretch of work from clock in to clock out, with its breaks. Worked
 * out from its marks (Services\Timers) until someone reviews it; then the
 * reviewer's times stand and the marks stay for the record.
 */
#[Fillable([
    'organization_id', 'unit_id', 'employee_id', 'open_for', 'work_date', 'status', 'flag', 'started_at', 'ended_at',
    'break_started_at', 'break_seconds', 'worked_minutes', 'reviewed_by', 'reviewed_at', 'review_note', 'version',
])]
class Timer extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const RUNNING = 'running';

    public const ON_BREAK = 'on_break';

    public const DONE = 'done';

    /** Stopped by itself: its time counts only once someone says when the work ended. */
    public const HELD = 'held';

    public const REJECTED = 'rejected';

    public const AUTO_STOPPED = 'auto_stopped';

    public const LONG_BREAK = 'long_break';

    protected $table = 'att_timers';

    public function open(): bool
    {
        return in_array($this->status, [self::RUNNING, self::ON_BREAK], true);
    }

    protected function casts(): array
    {
        return [
            'work_date' => 'immutable_date', 'started_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime',
            'break_started_at' => 'immutable_datetime', 'reviewed_at' => 'immutable_datetime',
            'break_seconds' => 'integer', 'worked_minutes' => 'integer', 'version' => 'integer',
        ];
    }
}
