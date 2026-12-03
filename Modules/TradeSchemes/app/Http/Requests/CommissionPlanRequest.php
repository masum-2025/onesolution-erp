<?php

namespace Modules\TradeSchemes\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Validation\Rule;
use Modules\TradeSchemes\Models\CommissionPlan;

/**
 * DL-4a-2: a commission plan: its name in each language, basis (invoice or
 * collection), a target (its dates and dealers) or dates with an optional
 * tier and / or territory, and its slabs (from an achievement %, the rate in
 * basis points; without a target one flat rate from 0%). Changing needs the
 * version seen; sending slabs replaces all of them.
 */
class CommissionPlanRequest extends StrictFormRequest
{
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
            'basis' => [$required, Rule::in(CommissionPlan::BASES)],
            'target_id' => ['sometimes', 'nullable', ...$id],
            'tier_id' => ['sometimes', 'nullable', ...$id, 'prohibits:target_id'],
            'territory_id' => ['sometimes', 'nullable', ...$id, 'prohibits:target_id'],
            'starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'slabs' => ['sometimes', 'array', 'max:20'],
            'slabs.*' => ['array:min_achievement_pct,rate_bp'],
            'slabs.*.min_achievement_pct' => ['required', 'integer', 'min:0', 'max:1000', 'distinct'],
            'slabs.*.rate_bp' => ['required', 'integer', 'min:0', 'max:10000'],
        ];
    }
}
