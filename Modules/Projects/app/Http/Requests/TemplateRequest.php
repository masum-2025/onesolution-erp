<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Validation\Rule;
use Modules\Projects\Models\Member;
use Modules\Projects\Models\Task;
use Modules\Projects\Models\Template;

/**
 * A template: its kind (when made: a task list, or a whole project), its
 * name per language, the service it is for, and all its steps (title per
 * language, due days after the start, priority, checklist and, in a project
 * template, the milestone's place from 1). A project template also has its
 * length, milestones (title, days after the start, share of the price in
 * basis points) and team roles (role, label, how many). The version seen
 * when changing it.
 */
class TemplateRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $languages = 'array:'.implode(',', LanguageRegistry::codes());

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'kind' => [$creating ? 'sometimes' : 'prohibited', Rule::in(Template::KINDS)],
            'planned_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'name' => ['required', $languages],
            'name.en' => ['required', 'string', 'max:120'],
            'name.*' => ['nullable', 'string', 'max:120'],
            'service' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'steps' => ['required', 'array', 'min:1', 'max:200'],
            'steps.*' => ['array:title,due_after_days,priority,checklist,milestone'],
            'steps.*.title' => ['required', $languages],
            'steps.*.title.en' => ['required', 'string', 'max:200'],
            'steps.*.title.*' => ['nullable', 'string', 'max:200'],
            'steps.*.due_after_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'steps.*.priority' => ['sometimes', Rule::in(Task::PRIORITIES)],
            'steps.*.checklist' => ['nullable', 'array', 'max:200'],
            'steps.*.checklist.*' => ['required', $languages],
            'steps.*.checklist.*.en' => ['required', 'string', 'max:200'],
            'steps.*.checklist.*.*' => ['nullable', 'string', 'max:200'],
            'steps.*.milestone' => ['nullable', 'integer', 'min:1'],
            'milestones' => ['sometimes', 'array', 'max:200'],
            'milestones.*' => ['array:title,due_after_days,share_bp'],
            'milestones.*.title' => ['required', $languages],
            'milestones.*.title.en' => ['required', 'string', 'max:200'],
            'milestones.*.title.*' => ['nullable', 'string', 'max:200'],
            'milestones.*.due_after_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'milestones.*.share_bp' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'roles' => ['sometimes', 'array', 'max:20'],
            'roles.*' => ['array:role,label,people'],
            'roles.*.role' => ['required', Rule::in(Member::ROLES)],
            'roles.*.label' => ['nullable', $languages],
            'roles.*.label.*' => ['nullable', 'string', 'max:80'],
            'roles.*.people' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }
}
