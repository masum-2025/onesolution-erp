<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A realised export document set in a cash incentive claim, with its base (own currency).
 */
#[Fillable(['organization_id', 'claim_id', 'export_doc_id', 'base_minor'])]
class IncentiveClaimDoc extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_incentive_claim_docs';

    protected function casts(): array
    {
        return ['base_minor' => 'integer'];
    }
}
