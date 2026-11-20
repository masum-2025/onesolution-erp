<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A BTB L/C the bank paid out of a realisation (marked paid by it).
 */
#[Fillable(['organization_id', 'realisation_id', 'btb_lc_id', 'amount_minor'])]
class RealisationBtb extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_realisation_btbs';

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }
}
