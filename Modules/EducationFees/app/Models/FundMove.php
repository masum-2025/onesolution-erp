<?php

namespace Modules\EducationFees\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A line in a donor's fund, never changed: gift (+), bill_paid (−),
 * stipend (−), reversal (+, a voided scholarship receipt), returned (+, a
 * cancelled bill the fund paid). The balance is the sum.
 */
#[Fillable(['organization_id', 'unit_id', 'donor_id', 'scholarship_id', 'award_id', 'student_id', 'kind', 'amount_minor', 'currency', 'method', 'reference', 'moved_on', 'bill_id', 'receipt_id', 'stipend_id', 'note', 'created_by', 'op_id'])]
class FundMove extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['gift', 'bill_paid', 'stipend', 'reversal', 'returned'];

    protected $table = 'fee_fund_moves';

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'moved_on' => 'immutable_date'];
    }
}
