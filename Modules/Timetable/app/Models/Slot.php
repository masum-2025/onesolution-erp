<?php

namespace Modules\Timetable\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One class of a section's week: day, period, subject, teacher, room and group.
 */
#[Fillable(['organization_id', 'timetable_id', 'day', 'period_id', 'starts_at', 'ends_at', 'subject_id', 'teacher_id', 'room_id', 'group_label', 'op_id', 'version'])]
class Slot extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'tt_slots';

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }
}
