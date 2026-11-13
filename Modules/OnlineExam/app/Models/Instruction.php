<?php

namespace Modules\OnlineExam\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Text a student reads before a test starts.
 */
#[Fillable(['organization_id', 'unit_id', 'title', 'body', 'is_active', 'created_by', 'version'])]
class Instruction extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'oex_instructions';

    protected $attributes = ['is_active' => true, 'version' => 1];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'version' => 'integer'];
    }
}
