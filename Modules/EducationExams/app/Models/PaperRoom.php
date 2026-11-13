<?php

namespace Modules\EducationExams\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A room where a paper is sat, by a section or the whole class (section empty).
 */
#[Fillable(['organization_id', 'exam_id', 'paper_id', 'section_id', 'room_id', 'room_name', 'sort_order'])]
class PaperRoom extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'exm_paper_rooms';

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }
}
