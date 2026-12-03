<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A trade scheme: its kind, who it is for, from when to when, its budget and its approval. */
#[Fillable(['organization_id', 'unit_id', 'number', 'kind', 'basis', 'currency', 'tier_id', 'territory_id', 'dealer_id', 'budget_id', 'starts_on', 'ends_on', 'status', 'note', 'created_by', 'submitted_by', 'approved_by', 'approved_at', 'status_reason', 'op_id', 'version'])]
class Scheme extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const KINDS = ['slab_discount', 'free_goods', 'cash_back', 'combo'];

    public const BASES = ['quantity', 'value'];

    public const STATUSES = ['draft', 'pending', 'active', 'rejected', 'ended'];

    protected $attributes = ['version' => 1];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'ts_schemes';

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'approved_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
