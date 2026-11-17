<?php

namespace Modules\Recognition\Http\Requests;

/** On or off the website's wall of fame; consent_note records how the person (or guardian) agreed, when staff took it. */
class WebRequest extends RecognitionRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'show_on_web' => ['required', 'boolean'],
            'consent_note' => ['nullable', 'string', 'min:3', 'max:300'],
            'base_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
