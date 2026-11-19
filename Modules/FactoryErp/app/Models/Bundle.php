<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pieces of one variant and one shade from a lay, tied together with a code
 * to scan; voided with its lay (or when the lay is bundled again), never deleted.
 */
#[Fillable(['organization_id', 'cutting_id', 'order_id', 'number', 'code', 'variant_key', 'quantity', 'ply_from', 'ply_to', 'shade', 'stage_id', 'moved_at', 'voided_at', 'version'])]
class Bundle extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_bundles';

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['number' => 'integer', 'quantity' => 'integer', 'ply_from' => 'integer', 'ply_to' => 'integer', 'moved_at' => 'immutable_datetime', 'voided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
