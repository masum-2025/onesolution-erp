<?php

namespace Modules\NoCode\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** The next number of a no-code app's entity per year (VB-5b). */
#[Fillable(['organization_id', 'app_key', 'entity', 'year', 'next'])]
class Sequence extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'nocode_sequences';

    protected function casts(): array
    {
        return ['year' => 'integer', 'next' => 'integer'];
    }
}
