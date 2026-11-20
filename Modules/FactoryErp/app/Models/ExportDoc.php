<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A set of export documents for shipments under one L/C, presented to the bank; shipments in ExportDocShipment, checklist in ExportDocItem.
 */
#[Fillable(['organization_id', 'unit_id', 'lc_id', 'number', 'currency', 'value_minor', 'status', 'submitted_on', 'bank_ref', 'accepted_on', 'due_on', 'buyer_waived',
    'discrepancies', 'bank_notes', 'note', 'created_by', 'version'])]
class ExportDoc extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    /** Statuses that hold their shipments (all but cancelled). */
    public const LIVE = ['draft', 'submitted', 'discrepant', 'accepted', 'realised'];

    protected $table = 'fac_export_docs';

    protected $attributes = ['status' => 'draft', 'value_minor' => 0, 'buyer_waived' => false, 'version' => 1];

    protected function casts(): array
    {
        return [
            'submitted_on' => 'immutable_date', 'accepted_on' => 'immutable_date', 'due_on' => 'immutable_date', 'value_minor' => 'integer', 'buyer_waived' => 'boolean',
            'discrepancies' => 'array', 'bank_notes' => 'array', 'version' => 'integer',
        ];
    }
}
