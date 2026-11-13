<?php

namespace Modules\OnlineExam\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A section a test is for.
 */
#[Fillable(['organization_id', 'test_id', 'section_id'])]
class TestSection extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'oex_test_sections';

    protected function casts(): array
    {
        return [];
    }
}
