<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A dealer's commission in a run: base, target, achieved, achievement (basis points), rate and amount. */
#[Fillable(['organization_id', 'run_id', 'dealer_id', 'base_minor', 'target_amount', 'achieved', 'achievement_bp', 'rate_bp', 'amount_minor'])]
class CommissionLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'ts_commission_lines';

    protected function casts(): array
    {
        return ['base_minor' => 'integer', 'target_amount' => 'integer', 'achieved' => 'integer', 'achievement_bp' => 'integer', 'rate_bp' => 'integer', 'amount_minor' => 'integer'];
    }
}
