<?php

namespace Modules\Merchandising\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One milestone of a template: days from the ship date (negative = before) or from the order date. */
#[Fillable(['organization_id', 'template_id', 'code', 'anchor', 'offset_days', 'department', 'is_critical', 'sort_order'])]
class TnaTemplateTask extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const ANCHORS = ['ship_on', 'order_on'];

    public $timestamps = false;

    protected $table = 'mer_tna_template_tasks';

    /** @var list<string> */
    public array $translatable = ['name'];

    protected function casts(): array
    {
        return ['offset_days' => 'integer', 'is_critical' => 'boolean', 'sort_order' => 'integer'];
    }
}
