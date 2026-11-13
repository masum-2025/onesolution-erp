<?php

namespace Modules\EducationLectures\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A student's one answer to a homework: text and files, late when sent
 * after the due day. Submitted, checked (marks and a comment) or sent back
 * to do again (redo).
 */
#[Fillable(['organization_id', 'homework_id', 'student_id', 'submitted_by', 'body', 'submitted_at', 'is_late', 'status', 'marks', 'comment', 'checked_by', 'checked_at', 'op_id', 'version'])]
class Submission extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['submitted', 'checked', 'redo'];

    protected $table = 'lec_submissions';

    protected $attributes = ['status' => 'submitted', 'is_late' => false, 'version' => 1];

    protected function casts(): array
    {
        return ['submitted_at' => 'immutable_datetime', 'checked_at' => 'immutable_datetime', 'is_late' => 'boolean', 'marks' => 'integer', 'version' => 'integer'];
    }
}
