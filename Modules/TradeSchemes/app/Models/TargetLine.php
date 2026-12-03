<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A dealer's part of a target: all items, one item or one category, and the amount to reach (minor or milli). */
#[Fillable(['organization_id', 'target_id', 'dealer_id', 'item_id', 'category_id', 'amount'])]
class TargetLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'ts_target_lines';

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}
