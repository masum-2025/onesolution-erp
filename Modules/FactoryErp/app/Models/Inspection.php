<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * An end-line check of a line's pieces, a check at a QC-point stage, or an order's final inspection (sample from the AQL table; passes with no critical and majors and minors within their AQLs); voided with a reason, never deleted.
 */
#[Fillable(['organization_id', 'unit_id', 'order_id', 'line_id', 'stage_id', 'kind', 'inspected_on', 'hour', 'checked', 'defects', 'criticals', 'majors', 'minors', 'lot_size', 'aql', 'accept', 'accept_minor', 'result', 'note', 'created_by', 'voided_at', 'voided_by', 'void_reason', 'op_id', 'version'])]
class Inspection extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['endline', 'stage', 'final'];

    protected $attributes = ['version' => 1];

    protected $table = 'fac_inspections';

    protected function casts(): array
    {
        return ['inspected_on' => 'immutable_date', 'hour' => 'integer', 'checked' => 'integer', 'defects' => 'integer', 'criticals' => 'integer', 'majors' => 'integer', 'minors' => 'integer', 'accept_minor' => 'integer', 'lot_size' => 'integer', 'accept' => 'integer', 'voided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
