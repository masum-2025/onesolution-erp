<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** What a scheme cost on a delivery (discount, free goods, cash-back owed); never changed or removed. */
#[Fillable(['organization_id', 'scheme_id', 'budget_id', 'dealer_id', 'source_type', 'source_id', 'kind', 'amount_minor', 'currency', 'accrued_on'])]
class Accrual extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const UPDATED_AT = null;

    protected $table = 'ts_accruals';

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'accrued_on' => 'immutable_date'];
    }
}
