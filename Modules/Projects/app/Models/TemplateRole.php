<?php

namespace Modules\Projects\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A role a project template's team needs (PJ-4): manager, member or viewer, a label per language ("Auditor"), how many people. */
#[Fillable(['organization_id', 'template_id', 'sort_order', 'role', 'people'])]
class TemplateRole extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $table = 'prj_template_roles';

    /** @var list<string> */
    public array $translatable = ['label'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'people' => 'integer'];
    }
}
