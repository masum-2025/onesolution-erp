<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** From an achievement % of the target, the commission rate in basis points of the base. */
#[Fillable(['organization_id', 'plan_id', 'min_achievement_pct', 'rate_bp'])]
class CommissionSlab extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'ts_commission_slabs';

    protected function casts(): array
    {
        return ['min_achievement_pct' => 'integer', 'rate_bp' => 'integer'];
    }
}
