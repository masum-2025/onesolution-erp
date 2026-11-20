<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A purchase order a BTB L/C pays for: Procurement's (po_id) or a typed reference.
 */
#[Fillable(['organization_id', 'btb_lc_id', 'po_id', 'reference'])]
class BtbPurchaseOrder extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_btb_lc_pos';
}
