<?php

namespace Modules\DealerNetwork\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A dealer's KYC paper, agreement or photo, stored outside public and opened by a short-lived signed link. */
#[Fillable(['organization_id', 'dealer_id', 'kind', 'title', 'file_path', 'mime', 'size_bytes', 'uploaded_by'])]
class DealerFile extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['kyc', 'agreement', 'photo', 'other'];

    protected $table = 'dn_dealer_files';

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }
}
