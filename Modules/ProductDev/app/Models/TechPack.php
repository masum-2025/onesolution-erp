<?php

namespace Modules\ProductDev\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A style's tech pack, one version: the spec sheet (measurement points with
 * a value per size and a tolerance) and its files.
 *
 *   draft -> release -> released (read-only; the style's earlier released one becomes superseded)
 *   a change after release = a new draft version, starting from the last one's specs
 */
#[Fillable(['organization_id', 'unit_id', 'style_id', 'version_no', 'status', 'specs', 'note', 'created_by', 'op_id', 'version'])]
class TechPack extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'released', 'superseded'];

    protected $table = 'pd_tech_packs';

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'specs' => 'array', 'released_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
