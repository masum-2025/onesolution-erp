<?php

namespace Modules\FixedAssets\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A service, repair or inspection of an asset. */
#[Fillable(['organization_id', 'asset_id', 'done_on', 'kind', 'description', 'vendor', 'cost_minor', 'currency', 'next_due_on', 'created_by', 'op_id'])]
class Maintenance extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['service', 'repair', 'inspection'];

    protected $table = 'fixed_asset_maintenance';

    protected function casts(): array
    {
        return ['done_on' => 'immutable_date', 'next_due_on' => 'immutable_date', 'cost_minor' => 'integer'];
    }
}
