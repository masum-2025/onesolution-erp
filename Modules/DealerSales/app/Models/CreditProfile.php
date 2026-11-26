<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A dealer's credit: limit, credit days (null = the rule's) and hold. Changed only by an approved credit request. */
#[Fillable(['organization_id', 'dealer_id', 'limit_minor', 'currency', 'credit_days', 'on_hold', 'hold_reason', 'held_by', 'held_at', 'version'])]
class CreditProfile extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $attributes = ['limit_minor' => 0, 'on_hold' => false, 'version' => 1];

    protected $table = 'ds_credit_profiles';

    protected function casts(): array
    {
        return ['limit_minor' => 'integer', 'credit_days' => 'integer', 'on_hold' => 'boolean', 'held_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
