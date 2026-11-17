<?php

namespace Modules\FixedAssets\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** What one asset lost in a posted month (never changed). */
#[Fillable(['organization_id', 'run_id', 'asset_id', 'amount_minor', 'accumulated_minor'])]
class DepreciationLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fixed_asset_depreciation_lines';

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'accumulated_minor' => 'integer'];
    }
}
