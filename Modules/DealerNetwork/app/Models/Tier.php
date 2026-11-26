<?php

namespace Modules\DealerNetwork\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A kind of trading partner: primary ones buy from the company, secondary ones (outlets) from a primary dealer. */
#[Fillable(['organization_id', 'code', 'kind', 'sort_order', 'is_active', 'version'])]
class Tier extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $attributes = ['is_active' => true, 'version' => 1];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'dn_tiers';

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'is_active' => 'boolean', 'version' => 'integer'];
    }
}
