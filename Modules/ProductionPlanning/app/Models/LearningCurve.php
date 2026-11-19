<?php

namespace Modules\ProductionPlanning\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** How fast a line reaches full speed on a style: percent of full speed on working day 1, 2, … (the last step goes on). From a preset, editable; switched off, never removed. */
#[Fillable(['organization_id', 'code', 'steps', 'sort_order', 'is_active', 'version'])]
class LearningCurve extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $attributes = ['is_active' => true, 'version' => 1];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'pp_learning_curves';

    protected function casts(): array
    {
        return ['steps' => 'array', 'sort_order' => 'integer', 'is_active' => 'boolean', 'version' => 'integer'];
    }
}
