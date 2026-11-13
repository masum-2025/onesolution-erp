<?php

namespace Modules\OnlineExam\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A question picked for a test, with the marks it carries there.
 */
#[Fillable(['organization_id', 'test_id', 'question_id', 'marks_centi', 'sort_order'])]
class TestQuestion extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'oex_test_questions';

    protected function casts(): array
    {
        return ['marks_centi' => 'integer', 'sort_order' => 'integer'];
    }
}
