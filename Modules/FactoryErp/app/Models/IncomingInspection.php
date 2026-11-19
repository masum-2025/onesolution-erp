<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A lot of material checked when it comes in (4-point for roll goods, an AQL
 * sample or by eye), pass or fail, then decided (accept, reject, hold, use
 * with deviation); voided with a reason, never deleted.
 */
#[Fillable(['organization_id', 'unit_id', 'number', 'item_id', 'supplier_party_id', 'receipt_id', 'receipt_number', 'lot_no', 'method', 'basis', 'inspected_on',
    'lot_size', 'sample', 'aql', 'accept', 'points_max', 'defects', 'points', 'points_per_100_bp', 'result', 'decision', 'decided_by', 'decided_at', 'decision_note',
    'note', 'created_by', 'voided_at', 'voided_by', 'void_reason', 'op_id', 'version'])]
class IncomingInspection extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const METHODS = ['four_point', 'aql', 'visual'];

    public const DECISIONS = ['accept', 'reject', 'hold', 'deviation'];

    protected $attributes = ['version' => 1];

    protected $table = 'fac_incoming_inspections';

    protected function casts(): array
    {
        return ['inspected_on' => 'immutable_date', 'lot_size' => 'integer', 'sample' => 'integer', 'accept' => 'integer', 'points_max' => 'integer',
            'defects' => 'integer', 'points' => 'integer', 'points_per_100_bp' => 'integer', 'decided_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
