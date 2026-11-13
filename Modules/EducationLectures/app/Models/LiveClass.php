<?php

namespace Modules\EducationLectures\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A live class: a plain meeting link (Zoom, Google Meet, Jitsi, Teams, as
 * the rules allow; no vendor account) for a subject of a section at a
 * time. Scheduled or cancelled with a reason; whether it is on now or over
 * comes from the clock. The passcode is encrypted and never serialised.
 */
#[Fillable(['organization_id', 'unit_id', 'session_id', 'section_id', 'subject_id', 'teacher_id', 'posted_by', 'title', 'starts_at', 'ends_at', 'provider', 'join_url', 'meeting_code', 'passcode', 'note', 'status', 'cancelled_by', 'cancel_reason', 'op_id', 'version'])]
#[Hidden(['passcode'])]
class LiveClass extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['scheduled', 'cancelled'];

    protected $table = 'lec_live_classes';

    protected $attributes = ['status' => 'scheduled', 'version' => 1];

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'passcode' => 'encrypted', 'version' => 'integer'];
    }
}
