<?php

namespace Modules\ProductDev\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A line of a cost sheet; amount_minor worked out by CostSheets (for the sheet's per_pieces). */
#[Fillable(['organization_id', 'cost_sheet_id', 'component_id', 'kind', 'item_id', 'description', 'consumption_milli', 'wastage_bp', 'unit_price_minor', 'rate_bp', 'amount_minor', 'sort_order'])]
class CostSheetLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'pd_cost_sheet_lines';

    protected function casts(): array
    {
        return ['consumption_milli' => 'integer', 'wastage_bp' => 'integer', 'unit_price_minor' => 'integer', 'rate_bp' => 'integer', 'amount_minor' => 'integer', 'sort_order' => 'integer'];
    }
}
