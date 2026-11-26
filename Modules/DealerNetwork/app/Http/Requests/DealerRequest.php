<?php

namespace Modules\DealerNetwork\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\DealerNetwork\Services\Dealers;

/**
 * A distributor, dealer or retailer: territory, tier, outlet channel, the
 * dealer that serves it (for an outlet), name, owner, phone, e-mail,
 * address (line1, line2, area, city, postcode), place on the map in
 * micro-degrees, class A/B/C, registration numbers (only the company's
 * fields, checked by Dealers), a note. A new one may carry an op_id (made
 * offline, sent again safely); a change carries the version seen. The unit
 * that looks after it is the one in the address, or a unit below it.
 */
class DealerRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $need = $creating ? 'required' : 'sometimes';

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'op_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'unit_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'size:26'],
            'territory_id' => [$need, 'string', 'size:26'],
            'tier_id' => [$need, 'string', 'size:26'],
            'channel_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'parent_dealer_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'name' => [$need, 'string', 'min:2', 'max:150'],
            'owner_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\+?[0-9 ()-]{5,30}$/'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'address' => ['sometimes', 'nullable', 'array:'.implode(',', Dealers::ADDRESS_KEYS)],
            'address.*' => ['nullable', 'string', 'max:150'],
            'latitude_micro' => ['sometimes', 'nullable', 'integer', 'between:-90000000,90000000'],
            'longitude_micro' => ['sometimes', 'nullable', 'integer', 'between:-180000000,180000000'],
            'outlet_class' => ['sometimes', 'nullable', 'in:A,B,C'],
            'registration' => ['sometimes', 'nullable', 'array', 'max:8'],
            'registration.*' => ['nullable', 'string', 'max:60'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
