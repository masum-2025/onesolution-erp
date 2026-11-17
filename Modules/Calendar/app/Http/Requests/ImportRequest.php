<?php

namespace Modules\Calendar\Http\Requests;

use App\Platform\Support\Digits;
use App\Platform\Support\Http\StrictFormRequest;
use Modules\Calendar\Services\Holidays;

/**
 * Importing chosen public holidays of a year: which days (by key, each
 * possibly moved, for a moon day the government confirmed later) and into
 * students' holidays, staff days off or both.
 */
class ImportRequest extends StrictFormRequest
{
    protected function prepareForValidation(): void
    {
        $days = $this->input('days');
        if (is_array($days)) {
            $this->merge(['days' => array_map(fn ($day) => is_array($day) ? array_map(fn ($value) => is_string($value) ? Digits::latin(trim($value)) : $value, $day) : $day, $days)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'targets' => ['required', 'array', 'min:1', 'max:2'],
            'targets.*' => ['required', 'distinct', 'in:'.implode(',', Holidays::TARGETS)],
            'days' => ['required', 'array', 'min:1', 'max:60'],
            'days.*.key' => ['required', 'string', 'max:60', 'distinct'],
            'days.*.starts_on' => ['required', 'date_format:Y-m-d'],
            'days.*.ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:days.*.starts_on'],
        ];
    }
}
