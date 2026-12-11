<?php

namespace Modules\Projects\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One person on a project's team (PJ-2): manager, member or viewer. */
#[Fillable(['organization_id', 'project_id', 'user_id', 'role', 'added_by', 'op_id', 'version'])]
class Member extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const MANAGER = 'manager';

    public const MEMBER = 'member';

    public const VIEWER = 'viewer';

    public const ROLES = [self::MANAGER, self::MEMBER, self::VIEWER];

    protected $table = 'prj_members';

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }

    /** Tasks may be given to managers and members, not viewers. */
    public function works(): bool
    {
        return $this->role !== self::VIEWER;
    }
}
