<?php

namespace Modules\Timetable\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The weekly routine of one section of a session, on one bell schedule.
 */
#[Fillable(['organization_id', 'unit_id', 'session_id', 'section_id', 'level_id', 'starts_on', 'ends_on', 'bell_schedule_id', 'status', 'published_at', 'op_id', 'version'])]
class Timetable extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'published'];

    protected $table = 'tt_timetables';

    protected $attributes = ['status' => 'draft', 'version' => 1];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'published_at' => 'datetime', 'version' => 'integer'];
    }
}
