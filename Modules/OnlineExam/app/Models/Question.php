<?php

namespace Modules\OnlineExam\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A question of a class's subject in the bank (marks in hundredths; image on the private disk).
 */
#[Fillable(['organization_id', 'unit_id', 'level_id', 'subject_id', 'difficulty', 'type', 'body', 'image_path', 'image_mime', 'marks_centi', 'answer_key', 'explanation', 'is_active', 'created_by', 'op_id', 'version'])]
class Question extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const TYPES = ['single', 'multi', 'true_false', 'fill_blank', 'short'];

    public const DIFFICULTIES = ['easy', 'medium', 'hard'];

    /** Types answered by picking options. */
    public const CHOICE_TYPES = ['single', 'multi'];

    protected $table = 'oex_questions';

    protected $attributes = ['is_active' => true, 'version' => 1];

    protected function casts(): array
    {
        return ['marks_centi' => 'integer', 'answer_key' => 'array', 'is_active' => 'boolean', 'version' => 'integer'];
    }
}
