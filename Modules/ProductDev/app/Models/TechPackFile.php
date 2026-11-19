<?php

namespace Modules\ProductDev\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A file of a tech pack (sketch, spec, artwork, pattern), on the private disk, opened only through a signed link. */
#[Fillable(['organization_id', 'tech_pack_id', 'kind', 'title', 'file_path', 'mime', 'size_bytes', 'uploaded_by'])]
class TechPackFile extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['sketch', 'spec', 'artwork', 'pattern', 'other'];

    protected $table = 'pd_tech_pack_files';

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }
}
