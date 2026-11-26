<?php

namespace Modules\DealerSales\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A dealer price list: who it is for, from when to when, its approval and its lines. */
#[Fillable(['organization_id', 'unit_id', 'number', 'currency', 'tier_id', 'territory_id', 'dealer_id', 'starts_on', 'ends_on', 'status', 'replaces_id', 'note', 'created_by', 'submitted_by', 'approved_by', 'approved_at', 'status_reason', 'op_id', 'version'])]
class PriceList extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'pending', 'active', 'rejected', 'archived'];

    protected $attributes = ['version' => 1];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'ds_price_lists';

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'approved_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
