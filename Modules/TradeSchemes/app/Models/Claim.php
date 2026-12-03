<?php

namespace Modules\TradeSchemes\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** What is owed to a dealer (cash-back of an ended scheme, commission of an approved run); the amount never changes. */
#[Fillable(['organization_id', 'unit_id', 'number', 'dealer_id', 'kind', 'scheme_id', 'run_id', 'amount_minor', 'currency', 'status', 'credit_note_id', 'created_by', 'approved_by', 'approved_at', 'settled_by', 'settled_at', 'status_reason', 'open_key', 'version'])]
class Claim extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['cash_back', 'commission'];

    public const STATUSES = ['pending', 'approved', 'rejected', 'settled'];

    protected $attributes = ['version' => 1];

    protected $table = 'ts_claims';

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'approved_at' => 'immutable_datetime', 'settled_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
