<?php

namespace Modules\Procurement\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A vendor's procurement profile: on the approved list (approvers only), categories, notes. */
class SupplierProfileRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'approved' => ['sometimes', 'boolean'],
            'categories' => ['sometimes', 'nullable', 'array', 'max:20'],
            'categories.*' => ['string', 'max:60'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
