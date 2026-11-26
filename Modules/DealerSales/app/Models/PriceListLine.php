<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** An item's list (trade) price, dealer price and retail price (MRP) in a price list. */
#[Fillable(['organization_id', 'price_list_id', 'item_id', 'list_price_minor', 'dealer_price_minor', 'retail_price_minor'])]
class PriceListLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'ds_price_list_lines';

    protected function casts(): array
    {
        return ['list_price_minor' => 'integer', 'dealer_price_minor' => 'integer', 'retail_price_minor' => 'integer'];
    }
}
