<?php

namespace Modules\Education\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * EDU-3a: a photo or paper an applicant sent with an online application,
 * on the private disk; the office opens it through a short-lived signed link.
 */
#[Fillable(['organization_id', 'admission_id', 'kind', 'path', 'mime', 'size'])]
class AdmissionFile extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'edu_admission_files';

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }
}
