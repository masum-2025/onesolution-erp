<?php

namespace Modules\OnlineExam\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A timed test of a subject for sections of a class, open between two moments (UTC).
 */
#[Fillable(['organization_id', 'unit_id', 'session_id', 'level_id', 'subject_id', 'instruction_id', 'title', 'note', 'minutes', 'opens_at', 'closes_at', 'max_attempts', 'pass_type', 'pass_percent', 'pass_marks_centi', 'negative_percent', 'shuffle_questions', 'shuffle_options', 'question_mode', 'draw_easy', 'draw_medium', 'draw_hard', 'marks_each_centi', 'show_answers', 'status', 'published_at', 'exam_part_id', 'sent_to_paper_at', 'created_by', 'op_id', 'version'])]
class OnlineTest extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['draft', 'published', 'closed'];

    public const SHOW_ANSWERS = ['never', 'after_close', 'immediately'];

    protected $table = 'oex_tests';

    protected $attributes = ['status' => 'draft', 'negative_percent' => 0, 'question_mode' => 'fixed', 'draw_easy' => 0, 'draw_medium' => 0, 'draw_hard' => 0, 'version' => 1];

    protected function casts(): array
    {
        return ['opens_at' => 'immutable_datetime', 'closes_at' => 'immutable_datetime', 'published_at' => 'immutable_datetime', 'sent_to_paper_at' => 'immutable_datetime', 'minutes' => 'integer', 'max_attempts' => 'integer', 'pass_percent' => 'integer', 'pass_marks_centi' => 'integer', 'negative_percent' => 'integer', 'shuffle_questions' => 'boolean', 'shuffle_options' => 'boolean', 'draw_easy' => 'integer', 'draw_medium' => 'integer', 'draw_hard' => 'integer', 'marks_each_centi' => 'integer', 'version' => 'integer'];
    }
}
