<?php

namespace Modules\Procurement\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** What came in for one order line: accepted into stock and rejected. */
#[Fillable(['organization_id', 'receipt_id', 'order_line_id', 'quantity_milli', 'rejected_milli', 'batch_number', 'expires_on'])]
class ReceiptLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public $timestamps = false;

    protected $table = 'pro_receipt_lines';

    protected function casts(): array
    {
        return [
            'quantity_milli' => 'integer',
            'rejected_milli' => 'integer',
            'expires_on' => 'immutable_date',
        ];
    }
}
