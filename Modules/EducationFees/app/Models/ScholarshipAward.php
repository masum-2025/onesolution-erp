<?php

namespace Modules\EducationFees\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A student chosen for a scholarship: pending, active, rejected or ended. */
#[Fillable(['organization_id', 'unit_id', 'scholarship_id', 'student_id', 'starts_on', 'ends_on', 'status', 'concession_id', 'note', 'requested_by', 'decided_by', 'decided_at', 'decision_note', 'version'])]
class ScholarshipAward extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['pending', 'active', 'rejected', 'ended'];

    protected $table = 'fee_scholarship_awards';

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'decided_at' => 'immutable_datetime', 'version' => 'integer'];
    }

    /** Running on a day (active, or ended but still inside its dates). */
    public function runsOn(string $day): bool
    {
        return in_array($this->status, ['active', 'ended'], true) && $this->starts_on->toDateString() <= $day
            && ($this->ends_on === null || $this->ends_on->toDateString() >= $day);
    }
}
