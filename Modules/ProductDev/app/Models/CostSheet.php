<?php

namespace Modules\ProductDev\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * What one style costs and its price, one revision (amounts for per_pieces
 * pieces; piece_price_minor for one):
 *
 *   draft -> submit -> submitted -> approve (someone else) -> approved   (rule product_dev.cost_approval on)
 *   draft -> submit -> approved                                          (rule off)
 *   submitted -> return (with the reason) -> draft
 *   approved: read-only; a change is a new revision, and when that one is approved this one becomes superseded
 */
#[Fillable(['organization_id', 'unit_id', 'style_id', 'number', 'revision', 'currency_code', 'per_pieces', 'smv_milli', 'cost_per_minute_milli', 'overhead_bp', 'profit_bp', 'status', 'note', 'created_by', 'op_id', 'version'])]
class CostSheet extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'submitted', 'approved', 'superseded'];

    /** Not approved yet: at most one per style. */
    public const OPEN = ['draft', 'submitted'];

    protected $table = 'pd_cost_sheets';

    protected function casts(): array
    {
        return ['revision' => 'integer', 'per_pieces' => 'integer', 'smv_milli' => 'integer', 'cost_per_minute_milli' => 'integer', 'overhead_bp' => 'integer', 'profit_bp' => 'integer', 'material_minor' => 'integer', 'labour_minor' => 'integer', 'other_minor' => 'integer', 'overhead_minor' => 'integer', 'total_cost_minor' => 'integer', 'profit_minor' => 'integer', 'price_minor' => 'integer', 'piece_price_minor' => 'integer', 'approved_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
