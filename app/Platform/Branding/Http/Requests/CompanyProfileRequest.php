<?php

namespace App\Platform\Branding\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;

class CompanyProfileRequest extends StrictFormRequest
{
    private const PLAIN = 'regex:/^[^<>]+$/u';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $languages = implode(',', LanguageRegistry::codes());

        return [
            'base_version' => ['required', 'integer', 'min:0'],
            // Per language; empty = the company's own name.
            'name' => ['sometimes', 'nullable', "array:{$languages}"],
            'name.*' => ['string', 'min:2', 'max:150', self::PLAIN],
            'address' => ['sometimes', 'nullable', "array:{$languages}"],
            'address.*' => ['string', 'max:300', self::PLAIN],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[\p{N}+()\-,\/ ]+$/u'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'website' => ['sometimes', 'nullable', 'string', 'max:150', 'regex:#^(https?://)?[\p{L}\p{N}][\p{L}\p{M}\p{N}.-]*\.[\p{L}\p{M}]{2,}(/[^\s<>"]*)?$#u'],
            'registrations' => ['sometimes', 'nullable', 'array', 'list', 'max:8'],
            'registrations.*' => ['array:label,number'],
            'registrations.*.label' => ['required', 'string', 'max:40', self::PLAIN],
            'registrations.*.number' => ['required', 'string', 'max:60', self::PLAIN],
            'footer' => ['sometimes', 'nullable', "array:{$languages}"],
            'footer.*' => ['string', 'max:300', self::PLAIN],
            'show_logo' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['website.regex' => __('branding.validation.website')];
    }
}
