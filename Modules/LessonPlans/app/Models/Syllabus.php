<?php

namespace Modules\LessonPlans\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The syllabus of a subject for a class in a session, with an optional private file.
 */
#[Fillable(['organization_id', 'session_id', 'level_id', 'subject_id', 'note', 'file_path', 'file_name', 'file_mime', 'file_size_bytes', 'created_by', 'version'])]
class Syllabus extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'lesson_plan_syllabi';

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['file_size_bytes' => 'integer', 'version' => 'integer'];
    }
}
