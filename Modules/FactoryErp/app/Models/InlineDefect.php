<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * How many defects of one kind an inline check found.
 */
#[Fillable(['organization_id', 'inline_check_id', 'defect_type_id', 'count'])]
class InlineDefect extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_inline_defects';

    protected function casts(): array
    {
        return ['count' => 'integer'];
    }
}
