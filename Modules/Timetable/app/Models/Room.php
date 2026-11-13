<?php

namespace Modules\Timetable\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A room of a campus. One in use is switched off, never deleted.
 */
#[Fillable(['organization_id', 'unit_id', 'name', 'code', 'kind', 'capacity', 'is_active', 'version'])]
class Room extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const KINDS = ['classroom', 'lab', 'hall', 'other'];

    protected $table = 'tt_rooms';

    protected $attributes = ['kind' => 'classroom', 'is_active' => true, 'version' => 1];

    protected function casts(): array
    {
        return ['capacity' => 'integer', 'is_active' => 'boolean', 'version' => 'integer'];
    }
}
