<?php

namespace Modules\Projects\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Time a person worked on a project (PJ-6): one day, in minutes, on a task
 * or the project itself. Draft and returned entries are the person's to
 * change; submitted ones wait for the project's manager; approved ones are
 * locked; a billed one never changes again.
 */
#[Fillable(['organization_id', 'project_id', 'task_id', 'user_id', 'worked_on', 'minutes', 'note', 'billable', 'status', 'submitted_at', 'decided_at', 'decided_by', 'return_note', 'invoice_id', 'billed_at', 'billed_by', 'op_id', 'created_by', 'version'])]
class TimeEntry extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const RETURNED = 'returned';

    public const STATUSES = [self::DRAFT, self::SUBMITTED, self::APPROVED, self::RETURNED];

    /** The person may still change these. */
    public const CHANGEABLE = [self::DRAFT, self::RETURNED];

    protected $table = 'prj_time_entries';

    protected function casts(): array
    {
        return [
            'worked_on' => 'immutable_date',
            'submitted_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'billed_at' => 'immutable_datetime',
            'minutes' => 'integer',
            'billable' => 'boolean',
            'version' => 'integer',
        ];
    }

    public function isChangeable(): bool
    {
        return in_array($this->status, self::CHANGEABLE, true) && $this->invoice_id === null;
    }

    public function isBilled(): bool
    {
        return $this->invoice_id !== null;
    }
}
