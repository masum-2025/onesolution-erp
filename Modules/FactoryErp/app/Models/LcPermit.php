<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A paper a country wants for an L/C (Bangladesh: UD, UP): number, date, value, and a scan outside public storage.
 */
#[Fillable(['organization_id', 'lc_id', 'type', 'number', 'issued_on', 'value_minor', 'file_path', 'mime', 'size_bytes', 'note', 'created_by'])]
class LcPermit extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_lc_permits';

    protected function casts(): array
    {
        return ['issued_on' => 'immutable_date', 'value_minor' => 'integer', 'size_bytes' => 'integer'];
    }
}
