<?php

namespace Modules\Attendance\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A tap on the timer: op_id (a repeat is the same tap) and, for clocking in or out, where the phone is. */
class TimerStepRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['op_id' => ['required', 'string', 'max:64'], ...self::place()];
    }

    /** @return array<string, mixed> */
    public static function place(): array
    {
        return [
            'latitude_micro' => ['nullable', 'integer', 'required_with:longitude_micro,accuracy_m'],
            'longitude_micro' => ['nullable', 'integer', 'required_with:latitude_micro'],
            'accuracy_m' => ['nullable', 'integer', 'min:0', 'max:100000000', 'required_with:latitude_micro'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{latitude_micro: int, longitude_micro: int, accuracy_m: int}|null
     */
    public static function fix(array $data): ?array
    {
        return isset($data['latitude_micro'])
            ? ['latitude_micro' => (int) $data['latitude_micro'], 'longitude_micro' => (int) $data['longitude_micro'], 'accuracy_m' => (int) $data['accuracy_m']]
            : null;
    }
}
