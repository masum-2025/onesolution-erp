<?php

namespace Modules\FixedAssets\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One posted month of depreciation in a company (never changed). */
#[Fillable(['organization_id', 'period', 'period_end', 'total_minor', 'currency', 'asset_count', 'journal_id', 'posted_by'])]
class DepreciationRun extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fixed_asset_depreciation_runs';

    protected function casts(): array
    {
        return ['period_end' => 'immutable_date', 'total_minor' => 'integer', 'asset_count' => 'integer'];
    }
}
