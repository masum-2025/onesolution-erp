<?php

namespace Modules\FixedAssets\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** An asset handed to a person, and taken back. */
#[Fillable(['organization_id', 'asset_id', 'holder_type', 'holder_id', 'holder_name', 'assigned_on', 'due_on', 'returned_on', 'condition_out', 'condition_in', 'note', 'assigned_by', 'returned_by', 'op_id', 'return_op_id', 'version'])]
class Assignment extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const HOLDER_TYPES = ['employee', 'student', 'other'];

    protected $attributes = ['version' => 1];

    protected $table = 'fixed_asset_assignments';

    protected function casts(): array
    {
        return ['assigned_on' => 'immutable_date', 'due_on' => 'immutable_date', 'returned_on' => 'immutable_date', 'version' => 'integer'];
    }
}
