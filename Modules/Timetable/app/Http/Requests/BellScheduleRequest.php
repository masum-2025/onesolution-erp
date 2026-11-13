<?php

namespace Modules\Timetable\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;

/**
 * Adding or changing a bell schedule with its periods (sent whole). Its
 * campus is fixed once added; period order and overlaps are checked by Bells.
 */
class BellScheduleRequest extends StrictFormRequest
{
    /** Periods a day may have (breaks included). */
    private const MAX_PERIODS = 20;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $locales = implode(',', LanguageRegistry::codes());

        return [
            'unit_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'size:26'],
            'shift_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'name' => [$creating ? 'required' : 'sometimes', 'array:'.$locales],
            'name.en' => [$creating ? 'required' : 'sometimes', 'string', 'max:60'],
            'name.*' => ['nullable', 'string', 'max:60'],
            'is_active' => ['sometimes', 'boolean'],
            'periods' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:'.self::MAX_PERIODS],
            'periods.*' => ['array:id,number,name,starts_at,ends_at,is_break'],
            'periods.*.id' => ['nullable', 'string', 'size:26', 'distinct'],
            'periods.*.number' => ['required', 'integer', 'min:1', 'max:'.self::MAX_PERIODS],
            'periods.*.name' => ['required', 'array:'.$locales],
            'periods.*.name.en' => ['required', 'string', 'max:40'],
            'periods.*.name.*' => ['nullable', 'string', 'max:40'],
            'periods.*.starts_at' => ['required', 'date_format:H:i'],
            'periods.*.ends_at' => ['nullable', 'date_format:H:i'],
            'periods.*.is_break' => ['sometimes', 'boolean'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
