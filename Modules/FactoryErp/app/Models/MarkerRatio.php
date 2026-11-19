<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * How many pieces of one variant a marker gives per ply.
 */
#[Fillable(['organization_id', 'marker_id', 'variant_key', 'ratio'])]
class MarkerRatio extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_marker_ratios';

    protected function casts(): array
    {
        return ['ratio' => 'integer'];
    }
}
