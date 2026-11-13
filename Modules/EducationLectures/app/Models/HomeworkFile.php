<?php

namespace Modules\EducationLectures\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A file of a homework (submission_id null: the teacher's) or of a
 * student's submission, on the private disk, opened through a signed link.
 */
#[Fillable(['organization_id', 'homework_id', 'submission_id', 'name', 'mime', 'size_bytes', 'path', 'checksum', 'created_by'])]
class HomeworkFile extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'lec_homework_files';

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }
}
