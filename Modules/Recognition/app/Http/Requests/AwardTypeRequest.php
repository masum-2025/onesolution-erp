<?php

namespace Modules\Recognition\Http\Requests;

/** Adding or changing a kind of award: a code, a name per language (English or Bangla at least), a line about it. */
class AwardTypeRequest extends RecognitionRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $need = $creating ? 'required' : 'sometimes';

        return [
            'code' => [$need, 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => [$need, 'array:'.$this->locales()],
            'name.en' => ['nullable', 'string', 'min:2', 'max:100', $creating ? 'required_without:name.bn' : 'nullable'],
            'name.*' => ['nullable', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'array:'.$this->locales()],
            'description.*' => ['nullable', 'string', 'max:300'],
            'is_active' => ['sometimes', 'boolean'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
