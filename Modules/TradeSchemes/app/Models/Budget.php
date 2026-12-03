<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Trade money for a territory and / or a category (brand) for a period. */
#[Fillable(['organization_id', 'unit_id', 'territory_id', 'category_id', 'starts_on', 'ends_on', 'amount_minor', 'currency', 'status', 'note', 'created_by', 'op_id', 'version'])]
class Budget extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['active', 'closed'];

    protected $attributes = ['version' => 1];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'ts_budgets';

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'amount_minor' => 'integer', 'version' => 'integer'];
    }
}
