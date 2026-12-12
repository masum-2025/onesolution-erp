<?php

namespace Modules\Projects\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One line of a project's budget (PJ-7): a category and what it may cost, in
 * minor units of the company's currency.
 */
#[Fillable(['organization_id', 'project_id', 'category', 'note', 'amount_minor', 'currency', 'sort_order', 'op_id', 'created_by', 'version'])]
class BudgetLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    /** Categories with a name on screen; actual cost is matched to them. Any other text is the company's own category. */
    public const LABOUR = 'labour';

    public const MATERIALS = 'materials';

    public const EXPENSES = 'expenses';

    public const OTHER = 'other';

    public const CATEGORIES = [self::LABOUR, self::MATERIALS, self::EXPENSES, self::OTHER];

    protected $table = 'prj_budget_lines';

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'sort_order' => 'integer',
            'version' => 'integer',
        ];
    }
}
