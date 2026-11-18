<?php

namespace Modules\EducationFees\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A person or organization that gives money for scholarships (a record, no login). */
#[Fillable(['organization_id', 'unit_id', 'kind', 'name', 'phone', 'email', 'address', 'note', 'show_name', 'status', 'version'])]
class Donor extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['person', 'organization'];

    protected $table = 'fee_donors';

    protected function casts(): array
    {
        return ['show_name' => 'boolean', 'version' => 'integer'];
    }
}
