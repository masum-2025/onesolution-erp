<?php

namespace Modules\FixedAssets\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** An asset moved to another unit or room (never changed). */
#[Fillable(['organization_id', 'asset_id', 'from_unit_id', 'to_unit_id', 'from_location', 'to_location', 'moved_on', 'note', 'moved_by'])]
class Move extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fixed_asset_moves';

    protected function casts(): array
    {
        return ['moved_on' => 'immutable_date'];
    }
}
