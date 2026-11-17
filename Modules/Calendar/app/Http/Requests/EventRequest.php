<?php

namespace Modules\Calendar\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Digits;
use App\Platform\Support\Http\StrictFormRequest;
use Modules\Calendar\Models\Event;

/** Writing or changing a calendar event (days and times typed with Bangla digits read as 0-9). */
class EventRequest extends StrictFormRequest
{
    /** Longest event in one entry. */
    public const MAX_DAYS = 120;

    protected function prepareForValidation(): void
    {
        foreach (['starts_on', 'ends_on', 'starts_at', 'ends_at'] as $field) {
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
        $creating = $this->isMethod('post');
        $need = $creating ? 'required' : 'sometimes';
        $locales = implode(',', LanguageRegistry::codes());

        return [
            'title' => [$need, 'array:'.$locales],
            'title.en' => [$creating ? 'required' : 'required_with:title', 'string', 'min:2', 'max:150'],
            'title.*' => ['nullable', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'array:'.$locales],
            'description.*' => ['nullable', 'string', 'max:2000'],
            'place' => ['sometimes', 'nullable', 'string', 'max:150'],
            'starts_on' => [$need, 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on', function (string $attribute, mixed $value, \Closure $fail) {
                $start = $this->input('starts_on');
                if (is_string($value) && is_string($start) && strtotime($value) - strtotime($start) > self::MAX_DAYS * 86400) {
                    $fail(__('calendar::calendar.validation.too_long', ['days' => self::MAX_DAYS]));
                }
            }],
            'starts_at' => ['sometimes', 'nullable', 'date_format:H:i'],
            'ends_at' => ['sometimes', 'nullable', 'date_format:H:i'],
            'kind' => ['sometimes', 'in:'.implode(',', Event::KINDS)],
            'audience' => ['sometimes', 'in:'.implode(',', Event::AUDIENCES)],
            'level_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
            'level_ids.*' => ['string', 'size:26'],
            'unit_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'show_on_website' => ['sometimes', 'boolean'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }

    /** Unknown fields are refused (the parent's check); an end time on the same day must come after the start time. */
    public function after(): array
    {
        return [...parent::after(), function ($validator) {
            $start = $this->input('starts_at');
            $end = $this->input('ends_at');
            $oneDay = ($this->input('ends_on') ?? $this->input('starts_on')) === $this->input('starts_on');
            if (is_string($start) && is_string($end) && $oneDay && $end <= $start) {
                $validator->errors()->add('ends_at', __('calendar::calendar.validation.end_time'));
            }
        }];
    }
}
