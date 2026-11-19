<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A bundle scanned at a stage: where it came from, who scanned it, and the
 * entry the scan wrote (a stage move or a sewing output; none where the
 * stage counts elsewhere). A bundle passes each stage once.
 */
#[Fillable(['organization_id', 'bundle_id', 'order_id', 'stage_id', 'from_stage_id', 'line_id', 'good', 'rejects', 'stage_move_id', 'output_id', 'created_by', 'op_id'])]
class BundleMove extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_bundle_moves';

    protected function casts(): array
    {
        return ['good' => 'integer', 'rejects' => 'integer'];
    }
}
