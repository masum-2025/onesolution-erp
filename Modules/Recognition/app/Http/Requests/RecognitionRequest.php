<?php

namespace Modules\Recognition\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Digits;
use App\Platform\Support\Http\StrictFormRequest;

/** A recognition form: unknown fields refused (the parent's check); dates and numbers typed with Bangla digits read as 0-9. */
abstract class RecognitionRequest extends StrictFormRequest
{
    /** @return list<string> Fields that may arrive with Bangla digits. */
    protected function digitFields(): array
    {
        return [];
    }

    protected function prepareForValidation(): void
    {
        foreach ($this->digitFields() as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $this->merge([$field => trim(Digits::latin($value))]);
            }
        }
    }

    /** The language codes a name may come in. */
    protected function locales(): string
    {
        return implode(',', LanguageRegistry::codes());
    }
}
