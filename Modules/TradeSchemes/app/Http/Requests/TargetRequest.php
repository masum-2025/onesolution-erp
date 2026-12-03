<?php

namespace Modules\TradeSchemes\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Validation\Rule;
use Modules\TradeSchemes\Models\Target;

/**
 * DL-4a-2: a target: its name in each language, basis (value or quantity),
 * period (monthly or quarterly, from the month or quarter of starts_on) and
 * its lines (a dealer for all items, one item or one category, and the
 * amount to reach). Changing needs the version seen; sending lines replaces
 * all of them.
 */
class TargetRequest extends StrictFormRequest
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
            'basis' => [$required, Rule::in(Target::BASES)],
            'period' => [$required, Rule::in(Target::PERIODS)],
            'starts_on' => [$required, 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'lines' => ['sometimes', 'array', 'max:2000'],
            'lines.*' => ['array:dealer_id,item_id,category_id,amount'],
            'lines.*.dealer_id' => ['required', ...$id],
            'lines.*.item_id' => ['nullable', ...$id],
            'lines.*.category_id' => ['nullable', ...$id],
            'lines.*.amount' => ['required', 'integer', 'min:1', 'max:'.self::MAX],
        ];
    }
}
