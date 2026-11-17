<?php

namespace Modules\Calendar\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Digits;
use App\Platform\Support\Http\StrictFormRequest;
use Closure;
use Modules\Calendar\Services\Holidays;

/** A holiday added from the calendar: for students, staff or both; days typed with Bangla digits read as 0-9. */
class HolidayRequest extends StrictFormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['starts_on', 'ends_on'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => Digits::latin(trim($this->input($field)))]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'targets' => ['required', 'array', 'min:1', 'max:2'],
            'targets.*' => ['required', 'distinct', 'in:'.implode(',', Holidays::TARGETS)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on', function (string $attribute, mixed $value, Closure $fail) {
                if (is_string($value) && strtotime($value) - strtotime((string) $this->input('starts_on')) > Holidays::MAX_DAYS * 86400) {
                    $fail(__('calendar::calendar.validation.too_long', ['days' => Holidays::MAX_DAYS]));
                }
            }],
            'name' => ['required', 'array:'.implode(',', LanguageRegistry::codes())],
            'name.en' => ['required', 'string', 'min:2', 'max:80'],
            'name.*' => ['nullable', 'string', 'max:80'],
            // Students' holidays only: some classes.
            'level_ids' => ['nullable', 'array', 'max:50'],
            'level_ids.*' => ['string', 'size:26'],
        ];
    }
}
