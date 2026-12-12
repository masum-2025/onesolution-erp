<?php

namespace Modules\Projects\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One step of a template: its title per language, how many days after the
 * start it is due, its priority, its checklist (PJ-4: a list of texts per
 * language) and, in a project template, its milestone (place from 1).
 */
#[Fillable(['organization_id', 'template_id', 'sort_order', 'due_after_days', 'priority', 'checklist', 'milestone_no'])]
class TemplateTask extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $table = 'prj_template_tasks';

    /** @var list<string> */
    public array $translatable = ['title'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'due_after_days' => 'integer', 'checklist' => 'array', 'milestone_no' => 'integer'];
    }

    /**
     * The checklist in a language (English, else the first text, when it has none).
     *
     * @return list<string>
     */
    public function checklistIn(?string $locale = null): array
    {
        return array_values(array_filter(array_map(
            fn (array $texts) => (string) ($texts[$locale ?? app()->getLocale()] ?? $texts['en'] ?? reset($texts) ?: ''),
            $this->checklist ?? [],
        ), fn (string $text) => $text !== ''));
    }
}
