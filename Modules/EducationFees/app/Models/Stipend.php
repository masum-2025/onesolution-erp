<?php

namespace Modules\EducationFees\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Cash to a student from a donor's fund: asked (pending), then paid or rejected by another person. */
#[Fillable(['organization_id', 'unit_id', 'award_id', 'scholarship_id', 'donor_id', 'student_id', 'amount_minor', 'currency', 'method', 'reference', 'paid_on', 'note', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note', 'op_id', 'version'])]
class Stipend extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['pending', 'paid', 'rejected'];

    protected $table = 'fee_stipends';

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'paid_on' => 'immutable_date', 'decided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
