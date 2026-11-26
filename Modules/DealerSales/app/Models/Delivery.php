<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Goods sent to a dealer against an order: never changed or removed (a return takes goods back). */
#[Fillable(['organization_id', 'unit_id', 'number', 'order_id', 'dealer_id', 'warehouse_id', 'delivered_on', 'currency', 'value_minor', 'cost_minor', 'invoice_id', 'journal_id', 'note', 'delivered_by', 'op_id'])]
class Delivery extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'ds_deliveries';

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Deliveries are append-only.'));
        static::deleting(fn () => throw new LogicException('Deliveries are append-only.'));
    }

    protected function casts(): array
    {
        return ['delivered_on' => 'immutable_date', 'value_minor' => 'integer', 'cost_minor' => 'integer'];
    }
}
