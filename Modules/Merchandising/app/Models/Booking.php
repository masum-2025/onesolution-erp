<?php

namespace Modules\Merchandising\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** The requisition (Procurement) raised for an order's materials; one per order. */
#[Fillable(['organization_id', 'unit_id', 'factory_order_id', 'requisition_id', 'booked_by'])]
class Booking extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'mer_bookings';

    protected function casts(): array
    {
        return [];
    }
}
