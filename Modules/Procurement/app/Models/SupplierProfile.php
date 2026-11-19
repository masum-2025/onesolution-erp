<?php

namespace Modules\Procurement\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** What procurement knows of a vendor: on the approved list or not, categories, notes. */
#[Fillable(['organization_id', 'party_id', 'approved', 'approved_by', 'categories', 'notes', 'version'])]
class SupplierProfile extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'pro_supplier_profiles';

    protected function casts(): array
    {
        return [
            'approved' => 'boolean',
            'categories' => 'array',
            'version' => 'integer',
        ];
    }
}
