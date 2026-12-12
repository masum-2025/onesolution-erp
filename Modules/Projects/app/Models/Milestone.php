<?php

namespace Modules\Projects\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A milestone of a project (PJ-3): a due day, a share of the price, the
 * tasks that belong to it. Open, done, or billed (an invoice in Accounting);
 * a billed one no longer changes.
 */
#[Fillable(['organization_id', 'project_id', 'title', 'due_on', 'amount_minor', 'currency_code', 'status', 'done_at', 'done_by', 'invoice_id', 'billed_at', 'billed_by', 'op_id', 'created_by', 'version'])]
class Milestone extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const OPEN = 'open';

    public const DONE = 'done';

    public const BILLED = 'billed';

    public const STATUSES = [self::OPEN, self::DONE, self::BILLED];

    protected $table = 'prj_milestones';

    protected function casts(): array
    {
        return [
            'due_on' => 'immutable_date',
            'done_at' => 'immutable_datetime',
            'billed_at' => 'immutable_datetime',
            'amount_minor' => 'integer',
            'version' => 'integer',
        ];
    }

    public function isBilled(): bool
    {
        return $this->status === self::BILLED;
    }
}
