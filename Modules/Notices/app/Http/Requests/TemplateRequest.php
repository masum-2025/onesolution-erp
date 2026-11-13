<?php

namespace Modules\Notices\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Adding or changing a template of notice wording. */
class TemplateRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $need = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$need, 'array', 'min:1'],
            'name.*' => ['nullable', 'string', 'max:80'],
            'title' => [$need, 'array', 'min:1'],
            'title.*' => ['nullable', 'string', 'max:150'],
            'body' => [$need, 'array', 'min:1'],
            'body.*' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
