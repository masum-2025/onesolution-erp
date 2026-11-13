<?php

namespace Modules\OnlineExam\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A student's answer to one question of an attempt, and its marks (by itself or by a teacher).
 */
#[Fillable(['organization_id', 'attempt_id', 'question_id', 'option_ids', 'text', 'seq', 'op_id', 'saved_at', 'marks_centi', 'is_correct', 'marked_by'])]
class Answer extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'oex_answers';

    protected function casts(): array
    {
        return ['option_ids' => 'array', 'seq' => 'integer', 'saved_at' => 'immutable_datetime', 'marks_centi' => 'integer', 'is_correct' => 'boolean'];
    }
}
