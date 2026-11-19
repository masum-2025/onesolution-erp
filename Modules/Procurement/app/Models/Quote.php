<?php

namespace Modules\Procurement\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A supplier's answer to a request for quotation; one is chosen when it is awarded. */
#[Fillable(['organization_id', 'rfq_id', 'party_id', 'reference', 'valid_until', 'lead_days', 'total_minor', 'chosen', 'created_by'])]
class Quote extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'pro_quotes';

    protected function casts(): array
    {
        return [
            'valid_until' => 'immutable_date',
            'lead_days' => 'integer',
            'total_minor' => 'integer',
            'chosen' => 'boolean',
        ];
    }
}
