<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One item of an order: quantity, the dealer's price fixed when sent, and how much is delivered. */
#[Fillable(['organization_id', 'order_id', 'item_id', 'quantity_milli', 'list_price_minor', 'unit_price_minor', 'scheme_discount_minor', 'is_free', 'schemes', 'amount_minor', 'price_list_id', 'delivered_milli'])]
class OrderLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $attributes = ['delivered_milli' => 0, 'list_price_minor' => 0, 'unit_price_minor' => 0, 'scheme_discount_minor' => 0, 'is_free' => false, 'amount_minor' => 0];

    protected $table = 'ds_order_lines';

    public function remainingMilli(): int
    {
        return max(0, $this->quantity_milli - $this->delivered_milli);
    }

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer', 'list_price_minor' => 'integer', 'unit_price_minor' => 'integer', 'scheme_discount_minor' => 'integer', 'is_free' => 'boolean', 'schemes' => 'array', 'amount_minor' => 'integer', 'delivered_milli' => 'integer'];
    }
}
