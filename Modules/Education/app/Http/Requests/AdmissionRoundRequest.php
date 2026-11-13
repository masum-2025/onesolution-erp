<?php

namespace Modules\Education\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;

/**
 * EDU-3a: a new admission round (POST) or a change to one (PATCH): the class
 * and session, dates, seats, the fee in minor units, the papers asked for
 * and words for the applicant. The campus comes from the address (or unit_id
 * below it); the currency is the company's.
 */
class AdmissionRoundRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $required = $creating ? 'required' : 'sometimes';
        $languages = implode(',', LanguageRegistry::codes());

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'unit_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'size:26'],
            'session_id' => [$required, 'string', 'size:26'],
            'program_id' => [$required, 'string', 'size:26'],
            'level_id' => [$required, 'string', 'size:26'],
            'name' => [$required, 'array:'.$languages],
            'name.*' => ['nullable', 'string', 'max:120'],
            'opens_on' => [$required, 'date_format:Y-m-d'],
            'closes_on' => [$required, 'date_format:Y-m-d'],
            'seats' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'fee_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'photo_required' => ['sometimes', 'boolean'],
            'test_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'instructions' => ['sometimes', 'nullable', 'array:'.$languages],
            'instructions.*' => ['nullable', 'string', 'max:2000'],
            'documents' => ['sometimes', 'array', 'max:12'],
            'documents.*' => ['array:key,name,required'],
            'documents.*.key' => ['required', 'string', 'max:30'],
            'documents.*.name' => ['required', 'array:'.$languages],
            'documents.*.name.*' => ['nullable', 'string', 'max:80'],
            'documents.*.required' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * A name in at least one language.
     *
     * @return array<string, mixed>
     */
    public function after(): array
    {
        return [...parent::after(), function ($validator) {
            $name = $this->input('name');
            if ($name !== null && (! is_array($name) || array_filter($name, fn ($text) => is_string($text) && trim($text) !== '') === [])) {
                $validator->errors()->add('name', __('education::education.validation.round_name'));
            }
        }];
    }
}
