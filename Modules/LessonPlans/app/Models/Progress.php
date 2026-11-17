<?php

namespace Modules\LessonPlans\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One topic in one section: planned days, the day it was taught and by whom, and the lecture or homework it links to.
 */
#[Fillable(['organization_id', 'syllabus_id', 'topic_id', 'section_id', 'subject_id', 'planned_start', 'planned_end', 'done_on', 'done_by', 'teacher_id', 'note', 'lecture_id', 'homework_id', 'op_id', 'version'])]
class Progress extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'lesson_plan_progress';

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['planned_start' => 'immutable_date', 'planned_end' => 'immutable_date', 'done_on' => 'immutable_date', 'version' => 'integer'];
    }
}
