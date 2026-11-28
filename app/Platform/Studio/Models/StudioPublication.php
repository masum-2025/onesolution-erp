<?php

namespace App\Platform\Studio\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One version of a no-code app (VB-5a): a frozen blueprint, sent by one
 * house owner and decided by another. Written only by the Publications
 * service; an approved version's blueprint never changes.
 */
#[Table('studio_publications')]
#[Fillable(['partner_id', 'blueprint_id', 'key', 'version', 'name', 'blueprint', 'sha256', 'status', 'note', 'submitted_by'])]
class StudioPublication extends Model
{
    use HasUlids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const RETIRED = 'retired';

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'blueprint' => 'array',
            'version' => 'integer',
            'decided_at' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }
}
