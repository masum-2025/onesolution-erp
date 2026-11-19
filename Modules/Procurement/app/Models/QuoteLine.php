<?php

namespace Modules\Procurement\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A supplier's price for one line of a request for quotation. */
#[Fillable(['organization_id', 'quote_id', 'rfq_line_id', 'unit_price_minor'])]
class QuoteLine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public $timestamps = false;

    protected $table = 'pro_quote_lines';

    protected function casts(): array
    {
        return [
            'unit_price_minor' => 'integer',
        ];
    }
}
