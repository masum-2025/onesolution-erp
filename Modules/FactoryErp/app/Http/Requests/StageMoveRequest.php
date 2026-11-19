<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Pieces of an order through a stage nothing else reports into: the stage,
 * the line (or work centre, when one did it), the day (today when left
 * out), the hour, good pieces and rejects per variant.
 */
class StageMoveRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::fields();
    }

    /**
     * The same checks for an entry that comes later from an offline phone.
     *
     * @return array<string, mixed>
     */
    public static function fields(): array
    {
        return [
            'order_id' => ['required', 'string', 'size:26'],
            'stage_id' => ['required', 'string', 'size:26'],
            'line_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'worked_on' => ['sometimes', 'date_format:Y-m-d'],
            'hour' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:23'],
            'lines' => ['required', 'array', 'min:1', 'max:300'],
            'lines.*.variant' => ['sometimes', 'array', 'max:3'],
            'lines.*.variant.*' => ['required', 'string', 'max:40'],
            // Keys are built by the server only.
            'lines.*.variant_key' => ['prohibited'],
            'lines.*.good' => ['required', 'integer', 'min:0', 'max:100000'],
            'lines.*.rejects' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'op_id' => ['nullable', 'string', 'max:60'],
        ];
    }
}
