<?php

namespace Modules\ProductDev\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A line a cost sheet is made of: material (consumption x price, with
 * wastage), fixed (an amount) or percent (of materials, labour and fixed
 * costs). Switched off, never removed.
 */
#[Fillable(['organization_id', 'code', 'kind', 'sort_order', 'is_active', 'version'])]
class CostComponent extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const KINDS = ['material', 'fixed', 'percent'];

    protected $attributes = ['is_active' => true, 'version' => 1];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'pd_cost_components';

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'is_active' => 'boolean', 'version' => 'integer'];
    }
}
