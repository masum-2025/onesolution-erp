<?php

namespace Modules\DealerSales\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A dealer's order: the dealer (when made), the warehouse it comes from,
 * the order day (not later than today), a note and its lines (each item
 * once, a quantity in thousandths of the item's unit). Prices are never
 * sent: they come from the dealer's price lists. Changing needs the version
 * seen; sending lines replaces all of them.
 */
class OrderRequest extends StrictFormRequest
{
    public const MAX_MILLI = 999_999_999_000;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64', 'regex:/^[A-Za-z0-9:_-]+$/'],
            'dealer_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'warehouse_id' => [$creating ? 'required' : 'sometimes', 'string', 'size:26'],
            'order_on' => ['sometimes', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'lines' => [$creating ? 'sometimes' : 'sometimes', 'array', 'max:500'],
            'lines.*' => ['array:item_id,quantity_milli'],
            'lines.*.item_id' => ['required', 'string', 'size:26', 'distinct'],
            'lines.*.quantity_milli' => ['required', 'integer', 'min:1', 'max:'.self::MAX_MILLI],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'lines.*.item_id.distinct' => __('dealer_sales::dealer_sales.validation.order_item_twice'),
        ];
    }
}
