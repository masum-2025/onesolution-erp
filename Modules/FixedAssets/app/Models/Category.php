<?php

namespace Modules\FixedAssets\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A kind of asset and how it loses value. */
#[Fillable(['organization_id', 'code', 'method', 'life_months', 'rate_bp', 'residual_bp', 'cost_key', 'is_active', 'version'])]
class Category extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const METHODS = ['straight_line', 'reducing_balance'];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'fixed_asset_categories';

    protected function casts(): array
    {
        return ['life_months' => 'integer', 'rate_bp' => 'integer', 'residual_bp' => 'integer', 'is_active' => 'boolean', 'version' => 'integer'];
    }
}
