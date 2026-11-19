<?php

namespace Modules\Merchandising\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * What a buyer asked for:
 *
 *   open -> (first quotation sent) quoted -> (a quotation accepted) won
 *   open | quoted -> lose (with the reason) -> lost;  open | quoted -> cancel -> cancelled
 *
 * A won inquiry becomes a factory order once (factory_order_id).
 */
#[Fillable(['organization_id', 'unit_id', 'number', 'buyer_id', 'style_id', 'title', 'season', 'quantity', 'currency_code', 'target_price_minor', 'target_ship_on', 'received_on', 'merchandiser_id', 'status', 'lost_reason', 'factory_order_id', 'note', 'created_by', 'op_id', 'version'])]
class Inquiry extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['open', 'quoted', 'won', 'lost', 'cancelled'];

    protected $table = 'mer_inquiries';

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'target_price_minor' => 'integer', 'target_ship_on' => 'immutable_date', 'received_on' => 'immutable_date', 'version' => 'integer'];
    }
}
