<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pieces of one variant that finished a stage no other step reports into
 * (wash, print, assemble …): good and rejects. Voided with a reason, never deleted.
 */
#[Fillable(['organization_id', 'unit_id', 'order_id', 'stage_id', 'line_id', 'variant_key', 'good', 'rejects', 'skipped', 'worked_on', 'hour', 'created_by', 'voided_at', 'voided_by', 'void_reason', 'op_id', 'version'])]
class StageMove extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $attributes = ['rejects' => 0, 'skipped' => false, 'version' => 1];

    protected $table = 'fac_stage_moves';

    protected function casts(): array
    {
        return ['good' => 'integer', 'rejects' => 'integer', 'skipped' => 'boolean', 'worked_on' => 'immutable_date', 'hour' => 'integer', 'voided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
