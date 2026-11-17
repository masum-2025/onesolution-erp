<?php

namespace Modules\LessonPlans\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A lesson (chapter) of a syllabus.
 */
#[Fillable(['organization_id', 'syllabus_id', 'title', 'note', 'sort_order', 'version'])]
class Lesson extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'lesson_plan_lessons';

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'version' => 'integer'];
    }
}
