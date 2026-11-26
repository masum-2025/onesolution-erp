<?php

namespace Modules\DealerSales\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;

/**
 * A dealer price list: its name in each language, who it is for (nobody
 * named = every dealer; a tier and / or a territory; or one dealer alone),
 * its dates and currency, and its lines (each item once: list price, dealer
 * price not above it, retail price not below the dealer price). Changing
 * needs the version seen; sending lines replaces all of them.
 */
class PriceListRequest extends StrictFormRequest
{
    public const MAX_MINOR = 999_999_999_999;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $locales = implode(',', LanguageRegistry::codes());
        $required = $creating ? 'required' : 'sometimes';
        $money = ['integer', 'min:0', 'max:'.self::MAX_MINOR];

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64', 'regex:/^[A-Za-z0-9:_-]+$/'],
            'unit_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'size:26'],
            'name' => [$required, 'array:'.$locales],
            'name.en' => [$required, 'string', 'min:2', 'max:120'],
            'name.*' => ['nullable', 'string', 'max:120'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'tier_id' => ['sometimes', 'nullable', 'string', 'size:26', 'prohibits:dealer_id'],
            'territory_id' => ['sometimes', 'nullable', 'string', 'size:26', 'prohibits:dealer_id'],
            'dealer_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'starts_on' => [$required, 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'lines' => ['sometimes', 'array', 'max:2000'],
            'lines.*' => ['array:item_id,list_price_minor,dealer_price_minor,retail_price_minor'],
            'lines.*.item_id' => ['required', 'string', 'size:26', 'distinct'],
            'lines.*.list_price_minor' => ['required', ...$money],
            'lines.*.dealer_price_minor' => ['required', ...$money, 'lte:lines.*.list_price_minor'],
            'lines.*.retail_price_minor' => ['nullable', ...$money, 'gte:lines.*.dealer_price_minor'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'lines.*.dealer_price_minor.lte' => __('dealer_sales::dealer_sales.validation.dealer_above_list'),
            'lines.*.retail_price_minor.gte' => __('dealer_sales::dealer_sales.validation.retail_below_dealer'),
            'lines.*.item_id.distinct' => __('dealer_sales::dealer_sales.validation.item_twice'),
        ];
    }
}
