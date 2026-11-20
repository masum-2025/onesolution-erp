<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Making or changing a draft export document set: the L/C (fixed once
 * made), its shipped shipments, a note.
 */
class ExportDocRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'lc_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'shipment_ids' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:50'],
            'shipment_ids.*' => ['string', 'size:26', 'distinct'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
