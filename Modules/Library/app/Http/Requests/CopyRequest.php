<?php

namespace Modules\Library\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Validation\Rule;
use Modules\Library\Services\Catalogue;

/** Changing one copy: its barcode, place, state (never on_loan by hand) or note. */
class CopyRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'barcode' => ['sometimes', 'nullable', 'string', 'max:50'],
            'unit_id' => ['sometimes', 'string', 'size:26'],
            'status' => ['sometimes', Rule::in(Catalogue::SETTABLE)],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'acquired_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'base_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
