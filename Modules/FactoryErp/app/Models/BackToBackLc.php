<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A back-to-back L/C opened for a supplier against a buyer's (master) L/C; the purchase orders it pays for in BtbPurchaseOrder.
 */
#[Fillable(['organization_id', 'unit_id', 'lc_id', 'number', 'opened_on', 'bank', 'supplier_id', 'currency', 'amount_minor', 'purpose', 'usance_days', 'expires_on',
    'status', 'accepted_on', 'accepted_minor', 'maturity_on', 'paid_on', 'paid_minor', 'note', 'created_by', 'version'])]
class BackToBackLc extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    /** What a BTB L/C buys (labels in factory_erp::factory.btb_purposes and the screens). */
    public const PURPOSES = ['fabric', 'yarn', 'trims', 'accessories', 'packing', 'other'];

    /** Statuses that count against the master L/C's limit (all but cancelled). */
    public const LIVE = ['open', 'accepted', 'paid', 'closed'];

    protected $table = 'fac_btb_lcs';

    protected $attributes = ['status' => 'open', 'usance_days' => 0, 'version' => 1];

    protected function casts(): array
    {
        return [
            'opened_on' => 'immutable_date', 'expires_on' => 'immutable_date', 'accepted_on' => 'immutable_date', 'maturity_on' => 'immutable_date', 'paid_on' => 'immutable_date',
            'amount_minor' => 'integer', 'accepted_minor' => 'integer', 'paid_minor' => 'integer', 'usance_days' => 'integer', 'version' => 'integer',
        ];
    }
}
