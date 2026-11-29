<?php

namespace Modules\NoCode\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A record of a no-code app's entity at a unit (VB-5b). Written only by Runtime\Records. */
#[Fillable(['organization_id', 'unit_id', 'app_key', 'entity', 'app_version', 'data', 'number', 'status', 'title', 'currency', 'created_by', 'updated_by', 'submitted_by', 'op_id'])]
class Record extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'nocode_records';

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['data' => 'array', 'app_version' => 'integer', 'version' => 'integer'];
    }
}
