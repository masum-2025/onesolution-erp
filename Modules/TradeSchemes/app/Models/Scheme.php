<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A trade scheme: its kind, who it is for, from when to when, its budget and its approval. */
#[Fillable(['organization_id', 'unit_id', 'number', 'kind', 'basis', 'currency', 'tier_id', 'territory_id', 'dealer_id', 'budget_id', 'starts_on', 'ends_on', 'status', 'note', 'created_by', 'submitted_by', 'approved_by', 'approved_at', 'status_reason', 'op_id', 'version', 'is_flash', 'starts_at', 'ends_at', 'total_cap_milli', 'dealer_cap_milli'])]
class Scheme extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const KINDS = ['slab_discount', 'free_goods', 'cash_back', 'combo'];

    /** DL-5a-1: what a flash offer may give (a price off or free goods, now). */
    public const FLASH_KINDS = ['slab_discount', 'free_goods'];

    public const BASES = ['quantity', 'value'];

    public const STATUSES = ['draft', 'pending', 'active', 'rejected', 'ended'];

    protected $attributes = ['version' => 1, 'is_flash' => false];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'ts_schemes';

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'approved_at' => 'immutable_datetime', 'version' => 'integer',
            'is_flash' => 'boolean', 'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'total_cap_milli' => 'integer', 'dealer_cap_milli' => 'integer',
        ];
    }
}
