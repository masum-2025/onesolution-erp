<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One item of a delivery: quantity, price and what it cost; never changed or removed. */
#[Fillable(['organization_id', 'delivery_id', 'order_line_id', 'item_id', 'quantity_milli', 'unit_price_minor', 'amount_minor', 'cost_minor'])]
class DeliveryLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'ds_delivery_lines';

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Delivery lines are append-only.'));
        static::deleting(fn () => throw new LogicException('Delivery lines are append-only.'));
    }

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer', 'unit_price_minor' => 'integer', 'amount_minor' => 'integer', 'cost_minor' => 'integer'];
    }
}
