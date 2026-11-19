<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A round of an operator's (or an operation's) pieces checked on a line, green / yellow / red; voided with a reason, never deleted.
 */
#[Fillable(['organization_id', 'unit_id', 'line_id', 'order_id', 'operation_id', 'employee_id', 'checked_on', 'round', 'checked', 'defects', 'colour', 'note', 'created_by', 'voided_at', 'voided_by', 'void_reason', 'op_id', 'version'])]
class InlineCheck extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const COLOURS = ['green', 'yellow', 'red'];

    protected $attributes = ['version' => 1];

    protected $table = 'fac_inline_checks';

    protected function casts(): array
    {
        return ['checked_on' => 'immutable_date', 'round' => 'integer', 'checked' => 'integer', 'defects' => 'integer', 'voided_at' => 'immutable_datetime', 'version' => 'integer'];
    }
}
