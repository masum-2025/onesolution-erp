<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Why a line stood still (name in each language, a category for reports); switched off, never removed.
 */
#[Fillable(['organization_id', 'code', 'category', 'sort_order', 'is_active', 'version'])]
class DowntimeReason extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const CATEGORIES = ['machine', 'material', 'power', 'quality', 'planning', 'other'];

    protected $attributes = ['is_active' => true, 'version' => 1];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'fac_downtime_reasons';

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'is_active' => 'boolean', 'version' => 'integer'];
    }
}
