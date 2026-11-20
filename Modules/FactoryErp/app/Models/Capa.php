<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A corrective and preventive action: open → done → closed (by a manager, not its owner) or cancelled; never deleted.
 */
#[Fillable(['organization_id', 'unit_id', 'number', 'source_kind', 'source_id', 'title', 'problem', 'root_cause', 'corrective', 'preventive', 'owner_id', 'due_on', 'status',
    'done_at', 'done_by', 'closed_at', 'closed_by', 'close_note', 'cancel_reason', 'created_by', 'op_id', 'version'])]
class Capa extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const SOURCES = ['incoming', 'inline', 'inspection', 'manual'];

    public const STATUSES = ['open', 'done', 'closed', 'cancelled'];

    protected $attributes = ['status' => 'open', 'version' => 1];

    protected $table = 'fac_capas';

    protected function casts(): array
    {
        return ['due_on' => 'immutable_date', 'done_at' => 'immutable_datetime', 'closed_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
