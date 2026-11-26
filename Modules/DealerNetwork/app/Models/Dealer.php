<?php

namespace Modules\DealerNetwork\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A distributor, dealer or retailer (outlet) with its territory, tier, status and papers. */
#[Fillable(['organization_id', 'unit_id', 'territory_id', 'tier_id', 'channel_id', 'parent_dealer_id', 'number', 'name', 'owner_name', 'phone', 'email', 'address', 'latitude_micro', 'longitude_micro', 'outlet_class', 'registration', 'status', 'crm_contact_id', 'acc_party_id', 'note', 'created_by', 'submitted_by', 'approved_by', 'approved_at', 'status_reason', 'op_id', 'version'])]
class Dealer extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['prospect', 'pending', 'active', 'suspended', 'closed'];

    protected $attributes = ['version' => 1];

    protected $table = 'dn_dealers';

    protected function casts(): array
    {
        return ['address' => 'array', 'registration' => 'array', 'latitude_micro' => 'integer', 'longitude_micro' => 'integer', 'approved_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
