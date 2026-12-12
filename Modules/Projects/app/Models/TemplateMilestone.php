<?php

namespace Modules\Projects\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A project template's milestone (PJ-4): its title per language, days after the start, its share of the price in basis points. */
#[Fillable(['organization_id', 'template_id', 'sort_order', 'due_after_days', 'share_bp'])]
class TemplateMilestone extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $table = 'prj_template_milestones';

    /** @var list<string> */
    public array $translatable = ['title'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'due_after_days' => 'integer', 'share_bp' => 'integer'];
    }
}
