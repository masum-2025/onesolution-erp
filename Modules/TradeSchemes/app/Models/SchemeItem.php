<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** An item or a category that counts for a scheme; for a combo, the least quantity of it. */
#[Fillable(['organization_id', 'scheme_id', 'item_id', 'category_id', 'min_quantity_milli'])]
class SchemeItem extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $attributes = ['min_quantity_milli' => 0];

    protected $table = 'ts_scheme_items';

    protected function casts(): array
    {
        return ['min_quantity_milli' => 'integer'];
    }
}
