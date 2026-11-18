<?php

namespace Modules\EducationFees\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A scholarship scheme: a discount the institution bears, or a donor's fund
 * that pays bills; percent (basis points) or a fixed amount per bill.
 */
#[Fillable(['organization_id', 'unit_id', 'donor_id', 'name', 'pays_as', 'mode', 'percent_bp', 'amount_minor', 'head_id', 'seats', 'criteria', 'starts_on', 'ends_on', 'status', 'version'])]
class Scholarship extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const PAYS_AS = ['discount', 'fund'];

    protected $table = 'fee_scholarships';

    protected function casts(): array
    {
        return ['percent_bp' => 'integer', 'amount_minor' => 'integer', 'seats' => 'integer', 'starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'version' => 'integer'];
    }
}
