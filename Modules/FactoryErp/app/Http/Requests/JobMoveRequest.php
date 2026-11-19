<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Pieces sent to a job-work vendor (quantity per variant) or back from it
 * (good and rejects per variant), on a day (today when left out).
 */
class JobMoveRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $sending = str_ends_with($this->path(), '/send');

        return [
            'moved_on' => ['sometimes', 'date_format:Y-m-d'],
            'lines' => ['required', 'array', 'min:1', 'max:300'],
            'lines.*.variant' => ['sometimes', 'array', 'max:3'],
            'lines.*.variant.*' => ['required', 'string', 'max:40'],
            'lines.*.quantity' => [$sending ? 'required' : 'prohibited', 'integer', 'min:0', 'max:100000'],
            'lines.*.good' => [$sending ? 'prohibited' : 'required', 'integer', 'min:0', 'max:100000'],
            'lines.*.rejects' => [$sending ? 'prohibited' : 'sometimes', 'integer', 'min:0', 'max:100000'],
            'lines.*.variant_key' => ['prohibited'],
            'op_id' => ['nullable', 'string', 'max:60'],
        ];
    }
}
