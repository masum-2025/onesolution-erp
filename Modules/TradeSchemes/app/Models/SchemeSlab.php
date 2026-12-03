<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** From a threshold (quantity milli or value minor) a scheme's reward: % off, % cash-back, or a free item and quantity. */
#[Fillable(['organization_id', 'scheme_id', 'threshold', 'discount_bp', 'cash_back_bp', 'free_item_id', 'free_quantity_milli', 'repeat'])]
class SchemeSlab extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $attributes = ['repeat' => false];

    protected $table = 'ts_scheme_slabs';

    protected function casts(): array
    {
        return ['threshold' => 'integer', 'discount_bp' => 'integer', 'cash_back_bp' => 'integer', 'free_quantity_milli' => 'integer', 'repeat' => 'boolean'];
    }
}
