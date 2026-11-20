<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A cash incentive claim on realised export document sets (in IncentiveClaimDoc), in the company's own currency.
 */
#[Fillable(['organization_id', 'unit_id', 'number', 'currency', 'base_minor', 'percent_bp', 'claimed_minor', 'status', 'filed_on', 'received_on', 'received_minor',
    'bank_ref', 'reject_reason', 'note', 'created_by', 'version'])]
class IncentiveClaim extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    /** Statuses that hold their sets (all but rejected). */
    public const LIVE = ['filed', 'received'];

    protected $table = 'fac_incentive_claims';

    protected $attributes = ['status' => 'filed', 'version' => 1];

    protected function casts(): array
    {
        return [
            'filed_on' => 'immutable_date', 'received_on' => 'immutable_date', 'base_minor' => 'integer', 'percent_bp' => 'integer', 'claimed_minor' => 'integer',
            'received_minor' => 'integer', 'version' => 'integer',
        ];
    }
}
