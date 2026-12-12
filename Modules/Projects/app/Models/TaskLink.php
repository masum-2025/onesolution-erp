<?php

namespace Modules\Projects\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** "to_task starts after from_task finishes" inside one project (PJ-8). */
#[Fillable(['organization_id', 'project_id', 'from_task_id', 'to_task_id', 'type', 'created_by'])]
class TaskLink extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const FINISH_TO_START = 'finish_to_start';

    public const TYPES = [self::FINISH_TO_START];

    protected $table = 'prj_task_links';
}
