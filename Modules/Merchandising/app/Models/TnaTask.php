<?php

namespace Modules\Merchandising\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One milestone of an order: planned and actual dates, who owns it. Its
 * state (done, late, due soon, waiting) is worked out on reading, never stored.
 */
#[Fillable(['organization_id', 'plan_id', 'code', 'anchor', 'offset_days', 'department', 'is_critical', 'planned_on', 'actual_on', 'owner_id', 'note', 'sort_order', 'version'])]
class TnaTask extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $table = 'mer_tna_tasks';

    /** @var list<string> */
    public array $translatable = ['name'];

    protected function casts(): array
    {
        return ['offset_days' => 'integer', 'is_critical' => 'boolean', 'planned_on' => 'immutable_date', 'actual_on' => 'immutable_date', 'sort_order' => 'integer', 'version' => 'integer'];
    }
}
