<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Part of a cleared collection on one invoice: the receipt Accounting made for it (voided when the cheque bounces). */
#[Fillable(['organization_id', 'collection_id', 'invoice_id', 'amount_minor', 'receipt_id', 'receipt_status'])]
class CollectionAllocation extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const UPDATED_AT = null;

    protected $table = 'ds_collection_allocations';

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'voided_at' => 'immutable_datetime'];
    }
}
