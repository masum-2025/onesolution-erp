<?php

namespace Modules\Projects\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One item of a task's checklist, ticked off by someone on the task (PJ-1). */
#[Fillable(['organization_id', 'task_id', 'title', 'sort_order', 'done_at', 'done_by', 'op_id', 'created_by', 'version'])]
class TaskItem extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'prj_task_items';

    protected function casts(): array
    {
        return [
            'done_at' => 'immutable_datetime',
            'sort_order' => 'integer',
            'version' => 'integer',
        ];
    }
}
