<?php

namespace Modules\TradeSchemes\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Validation\Rule;
use Modules\TradeSchemes\Models\Scheme;

/**
 * A trade scheme: its name in each language, kind and basis, who it is for
 * (nobody named = every dealer; a tier and / or a territory; or one dealer
 * alone), its budget and dates, the items or categories that count, and
 * its slabs (each threshold once). What reward a slab may carry follows the
 * kind (checked by Schemes). Changing needs the version seen; sending items
 * or slabs replaces all of them.
 */
class SchemeRequest extends StrictFormRequest
{
    public const MAX = 999_999_999_999;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $locales = implode(',', LanguageRegistry::codes());
        $required = $creating ? 'required' : 'sometimes';
        $id = ['string', 'size:26'];

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64', 'regex:/^[A-Za-z0-9:_-]+$/'],
            'unit_id' => [$creating ? 'nullable' : 'prohibited', ...$id],
            'name' => [$required, 'array:'.$locales],
            'name.en' => [$required, 'string', 'min:2', 'max:120'],
            'name.*' => ['nullable', 'string', 'max:120'],
            'kind' => [$required, Rule::in(Scheme::KINDS)],
            'basis' => [$required, Rule::in(Scheme::BASES)],
            'tier_id' => ['sometimes', 'nullable', ...$id, 'prohibits:dealer_id'],
            'territory_id' => ['sometimes', 'nullable', ...$id, 'prohibits:dealer_id'],
            'dealer_id' => ['sometimes', 'nullable', ...$id],
            'budget_id' => ['sometimes', 'nullable', ...$id],
            'starts_on' => [$required, 'date_format:Y-m-d'],
            'ends_on' => [$required, 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'items' => ['sometimes', 'array', 'max:500'],
            'items.*' => ['array:item_id,category_id,min_quantity_milli'],
            'items.*.item_id' => ['nullable', ...$id, 'required_without:items.*.category_id', 'distinct'],
            'items.*.category_id' => ['nullable', ...$id, 'distinct'],
            'items.*.min_quantity_milli' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX],
            'slabs' => ['sometimes', 'array', 'max:20'],
            'slabs.*' => ['array:threshold,discount_bp,cash_back_bp,free_item_id,free_quantity_milli,repeat'],
            'slabs.*.threshold' => ['required', 'integer', 'min:1', 'max:'.self::MAX, 'distinct'],
            'slabs.*.discount_bp' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'slabs.*.cash_back_bp' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'slabs.*.free_item_id' => ['nullable', ...$id],
            'slabs.*.free_quantity_milli' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX],
            'slabs.*.repeat' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'slabs.*.threshold.distinct' => __('trade_schemes::trade_schemes.validation.threshold_twice'),
            'items.*.item_id.distinct' => __('trade_schemes::trade_schemes.validation.item_twice'),
            'items.*.category_id.distinct' => __('trade_schemes::trade_schemes.validation.item_twice'),
        ];
    }
}
