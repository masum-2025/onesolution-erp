<?php

namespace Modules\LessonPlans\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A topic of a lesson, with how many periods it takes (optional).
 */
#[Fillable(['organization_id', 'syllabus_id', 'lesson_id', 'title', 'note', 'periods', 'sort_order', 'version'])]
class Topic extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'lesson_plan_topics';

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['periods' => 'integer', 'sort_order' => 'integer', 'version' => 'integer'];
    }
}
