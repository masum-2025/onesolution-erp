<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A scanned bundle at a stage: its code, the stage, the line (needed at the
 * sewing stage), rejects found (the rest are good), the hour.
 */
class BundleMoveRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::fields();
    }

    /**
     * The same checks for a scan that comes later from an offline phone.
     *
     * @return array<string, mixed>
     */
    public static function fields(): array
    {
        return [
            'code' => ['required', 'string', 'max:60'],
            'stage_id' => ['required', 'string', 'size:26'],
            'line_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'rejects' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'hour' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:23'],
            'op_id' => ['nullable', 'string', 'max:60'],
        ];
    }
}
