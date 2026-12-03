<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A target: what dealers should buy in a month or quarter, by value or quantity, and its approval. */
#[Fillable(['organization_id', 'unit_id', 'number', 'basis', 'period', 'starts_on', 'ends_on', 'currency', 'status', 'note', 'created_by', 'submitted_by', 'approved_by', 'approved_at', 'status_reason', 'op_id', 'version'])]
class Target extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const BASES = ['value', 'quantity'];

    public const PERIODS = ['monthly', 'quarterly'];

    public const STATUSES = ['draft', 'pending', 'active', 'rejected', 'closed'];

    protected $attributes = ['version' => 1];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $table = 'ts_targets';

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'approved_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
