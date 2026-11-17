<?php

namespace Modules\Library\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Adding or changing an e-book (multipart: the file with its details). */
class EbookRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'title' => [$creating ? 'required' : 'sometimes', 'array', 'min:1'],
            'title.*' => ['nullable', 'string', 'max:200'],
            'authors' => ['sometimes', 'nullable', 'string', 'max:255'],
            'edition' => ['sometimes', 'nullable', 'string', 'max:50'],
            'language' => ['sometimes', 'nullable', 'string', 'max:10'],
            'level_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'subject_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'is_active' => ['sometimes', 'boolean'],
            'file' => [$creating ? 'required' : 'sometimes', 'file'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
