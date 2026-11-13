<?php

namespace Modules\EducationExams\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Whether a student sat a paper (exam attendance).
 */
#[Fillable(['organization_id', 'exam_id', 'paper_id', 'section_id', 'student_id', 'present', 'marked_by', 'op_id', 'version'])]
class Sitting extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'exm_sittings';

    protected function casts(): array
    {
        return ['present' => 'boolean', 'version' => 'integer'];
    }
}
