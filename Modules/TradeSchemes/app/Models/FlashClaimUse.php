<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** DL-5a-1: what a delivery used of a flash claim; never changed or removed. */
#[Fillable(['organization_id', 'claim_id', 'delivery_id', 'quantity_milli'])]
class FlashClaimUse extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const UPDATED_AT = null;

    protected $table = 'ts_flash_claim_uses';

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer'];
    }
}
