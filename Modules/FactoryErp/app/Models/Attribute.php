<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One attribute of a set (Size): its code, name in each language and values to pick from.
 */
#[Fillable(['organization_id', 'attribute_set_id', 'code', 'suggestions', 'sort_order'])]
class Attribute extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'fac_attributes';

    protected function casts(): array
    {
        return ['suggestions' => 'array', 'sort_order' => 'integer'];
    }
}
