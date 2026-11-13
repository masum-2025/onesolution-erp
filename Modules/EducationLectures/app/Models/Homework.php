<?php

namespace Modules\EducationLectures\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Homework a teacher gives a section in a subject: due on a day (the
 * institution's local day), optional full marks. Draft, published, closed
 * (no more submissions) or withdrawn with a reason (never deleted once given).
 */
#[Fillable(['organization_id', 'unit_id', 'session_id', 'section_id', 'subject_id', 'teacher_id', 'posted_by', 'title', 'body', 'given_on', 'due_on', 'full_marks', 'status', 'published_at', 'withdrawn_by', 'withdrawn_reason', 'op_id', 'version'])]
class Homework extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'published', 'closed', 'withdrawn'];

    protected $table = 'lec_homework';

    protected $attributes = ['status' => 'draft', 'version' => 1];

    protected function casts(): array
    {
        return ['given_on' => 'immutable_date', 'due_on' => 'immutable_date', 'published_at' => 'immutable_datetime', 'full_marks' => 'integer', 'version' => 'integer'];
    }
}
