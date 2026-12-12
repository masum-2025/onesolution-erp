<?php

namespace Modules\Projects\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A file on a project or one of its tasks (PJ-5): kept on the private disk,
 * opened through a short signed link; shared with the client or not.
 */
#[Fillable(['organization_id', 'project_id', 'task_id', 'title', 'file_path', 'mime', 'size_bytes', 'shared_with_client', 'uploaded_by', 'op_id', 'version'])]
class ProjectFile extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'prj_files';

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'shared_with_client' => 'boolean',
            'version' => 'integer',
        ];
    }
}
