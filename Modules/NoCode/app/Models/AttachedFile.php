<?php

namespace Modules\NoCode\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A paper on a no-code record (VB-5c-2), kept on the private disk. Written only by Runtime\Files. */
#[Fillable(['organization_id', 'app_key', 'entity', 'record_id', 'title', 'file_path', 'mime', 'size_bytes', 'uploaded_by'])]
class AttachedFile extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'nocode_files';

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }
}
