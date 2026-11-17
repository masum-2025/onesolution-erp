<?php

namespace Modules\Library\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Money owed for a loan; the amount never changes, it is settled once. */
#[Fillable(['organization_id', 'unit_id', 'loan_id', 'member_id', 'kind', 'days_late', 'amount_minor', 'currency', 'status', 'bill_id', 'bill_number', 'method', 'reason', 'settled_at', 'settled_by', 'created_by', 'version'])]
class Fine extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'library_fines';

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['days_late' => 'integer', 'amount_minor' => 'integer', 'settled_at' => 'datetime', 'version' => 'integer'];
    }
}
