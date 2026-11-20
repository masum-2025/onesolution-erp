<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\FactoryErp\Models\BackToBackLc;

/**
 * Opening or changing a back-to-back L/C: the master L/C and supplier (fixed
 * once opened), number, bank, currency (the master's) and amount (minor
 * units), purpose, usance days (0 = at sight), dates, a note, the purchase
 * orders it pays for (Procurement's by id, or a typed reference), and the
 * tick that accepts going over the master's limit where the company allows it.
 */
class BtbLcRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $needed = $creating ? 'required' : 'sometimes';

        return [
            'lc_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'supplier_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'currency' => [$creating ? 'required' : 'prohibited', 'string', 'regex:/^[A-Z]{3}$/'],
            'number' => [$needed, 'string', 'min:2', 'max:60'],
            'opened_on' => [$creating ? 'required' : 'prohibited', 'date_format:Y-m-d'],
            'bank' => [$needed, 'string', 'min:2', 'max:150'],
            'amount_minor' => [$needed, 'integer', 'min:1', 'max:100000000000000'],
            'purpose' => [$needed, 'string', 'in:'.implode(',', BackToBackLc::PURPOSES)],
            'usance_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'expires_on' => [$needed, 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'purchase_orders' => ['sometimes', 'array', 'max:50'],
            'purchase_orders.*.po_id' => ['nullable', 'string', 'size:26', 'distinct'],
            'purchase_orders.*.reference' => ['required_without:purchase_orders.*.po_id', 'nullable', 'string', 'min:1', 'max:60'],
            'accept_over_limit' => ['sometimes', 'boolean'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
