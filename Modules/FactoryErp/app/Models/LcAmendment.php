<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A change to a master or BTB L/C's terms: old → new per field, asked by one person, approved or rejected by another.
 */
#[Fillable(['organization_id', 'unit_id', 'lc_kind', 'lc_id', 'number', 'changes', 'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note', 'version'])]
class LcAmendment extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_lc_amendments';

    protected $attributes = ['status' => 'pending', 'version' => 1];

    protected function casts(): array
    {
        return ['changes' => 'array', 'number' => 'integer', 'decided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
