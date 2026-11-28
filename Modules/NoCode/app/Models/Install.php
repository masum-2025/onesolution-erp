<?php

namespace Modules\NoCode\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A no-code app a company installed, at the approved version it runs. Written only by Installs. */
#[Fillable(['organization_id', 'app_key', 'publication_id', 'app_version', 'is_active', 'installed_by', 'updated_by'])]
class Install extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'nocode_installs';

    protected $attributes = ['is_active' => true, 'version' => 1];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'app_version' => 'integer', 'version' => 'integer'];
    }
}
