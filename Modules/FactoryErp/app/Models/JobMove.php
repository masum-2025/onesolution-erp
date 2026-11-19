<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pieces of one variant sent to the vendor (with a gate pass) or back from
 * it (good and rejects, written as the stage's pieces). Voided, never deleted.
 */
#[Fillable(['organization_id', 'job_order_id', 'order_id', 'kind', 'variant_key', 'quantity', 'rejects', 'moved_on', 'gate_pass_no', 'stage_move_id', 'created_by', 'voided_at', 'voided_by', 'void_reason', 'op_id', 'version'])]
class JobMove extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $attributes = ['rejects' => 0, 'version' => 1];

    protected $table = 'fac_job_moves';

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'rejects' => 'integer', 'moved_on' => 'immutable_date', 'voided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
