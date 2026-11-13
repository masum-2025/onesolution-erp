<?php

namespace Modules\OnlineExam\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A student's try at a test: the paper fixed at the start, the server's due time, the score once marked.
 */
#[Fillable(['organization_id', 'test_id', 'student_id', 'number', 'started_by', 'started_at', 'due_at', 'finished_at', 'finished_by', 'status', 'score_centi', 'full_centi', 'passed', 'paper', 'session_hash', 'marked_by', 'marked_at', 'version'])]
class Attempt extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    /** in_progress → marking (a short answer waits for a teacher) or marked. */
    public const STATUSES = ['in_progress', 'marking', 'marked'];

    protected $hidden = ['session_hash'];

    protected $table = 'oex_attempts';

    protected $attributes = ['status' => 'in_progress', 'version' => 1];

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'due_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime', 'marked_at' => 'immutable_datetime', 'number' => 'integer', 'score_centi' => 'integer', 'full_centi' => 'integer', 'passed' => 'boolean', 'paper' => 'array', 'version' => 'integer'];
    }
}
