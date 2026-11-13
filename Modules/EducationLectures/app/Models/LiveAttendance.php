<?php

namespace Modules\EducationLectures\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A student at a live class: when they joined from the portal, and what
 * the teacher marked (present or absent; null until marked).
 */
#[Fillable(['organization_id', 'live_class_id', 'student_id', 'joined_at', 'status', 'marked_by'])]
class LiveAttendance extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['present', 'absent'];

    protected $table = 'lec_live_attendance';

    protected function casts(): array
    {
        return ['joined_at' => 'immutable_datetime'];
    }
}
