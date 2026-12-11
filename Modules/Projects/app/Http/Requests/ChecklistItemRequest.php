<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A checklist item of a task: a new one (title, op_id when made offline),
 * or a change (base_version, then a new title and/or ticked or not).
 */
class ChecklistItemRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->isMethod('POST')) {
            return [
                'title' => ['required', 'string', 'min:1', 'max:200'],
                'op_id' => ['nullable', 'string', 'max:64'],
            ];
        }

        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'title' => ['sometimes', 'string', 'min:1', 'max:200'],
            'done' => ['sometimes', 'boolean'],
        ];
    }
}
