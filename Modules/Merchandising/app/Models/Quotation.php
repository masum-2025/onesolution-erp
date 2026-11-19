<?php

namespace Modules\Merchandising\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A price given to the buyer, one revision of the inquiry's quotation:
 *
 *   draft -> submit -> submitted -> approve -> approved -> send -> sent   (rule merchandising.quote_approval on)
 *   draft -> send -> sent                                                (rule off)
 *   submitted -> return (with the reason) -> draft
 *   sent -> accept -> accepted | reject (the buyer's reason) -> rejected
 *   sent | rejected -> revise: a new draft revision; a sent one becomes superseded
 *
 * Never changed once sent (a change is a new revision).
 */
#[Fillable(['organization_id', 'unit_id', 'inquiry_id', 'number', 'revision', 'currency_code', 'unit_price_minor', 'quantity', 'incoterm', 'payment_terms', 'valid_until', 'status', 'note', 'created_by', 'version'])]
class Quotation extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'submitted', 'approved', 'sent', 'accepted', 'rejected', 'superseded'];

    /** Not decided yet: at most one per inquiry. */
    public const OPEN = ['draft', 'submitted', 'approved', 'sent'];

    protected $table = 'mer_quotations';

    protected function casts(): array
    {
        return ['revision' => 'integer', 'unit_price_minor' => 'integer', 'quantity' => 'integer', 'valid_until' => 'immutable_date', 'approved_at' => 'immutable_datetime', 'sent_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
