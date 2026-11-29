<?php

namespace Modules\NoCode\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One searchable field of a no-code record (VB-5b), so lists never read JSON. */
#[Fillable(['organization_id', 'record_id', 'app_key', 'entity', 'field', 'text_value', 'number_value', 'date_value', 'unique_value'])]
class Value extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public $timestamps = false;

    protected $table = 'nocode_values';

    protected function casts(): array
    {
        return ['number_value' => 'integer'];
    }
}
