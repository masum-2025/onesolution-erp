<?php

namespace Modules\DealerNetwork\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;
use Modules\DealerNetwork\Services\Setup;

/**
 * A territory level, dealer tier or outlet channel: a code (lowercase), its
 * name in each language; tiers and channels also an order in lists and on
 * or off; a new tier its kind (primary buys from the company, secondary
 * from a dealer). Removing a level only needs the version seen.
 */
class SetupItemRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $kind = (string) $this->route('kind');
        $locales = implode(',', LanguageRegistry::codes());
        if ($this->isMethod('delete')) {
            return ['base_version' => ['required', 'integer', 'min:1']];
        }

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'regex:/^[a-z][a-z0-9_]{0,29}$/'],
            'name' => [$creating ? 'required' : 'sometimes', 'array:'.$locales],
            'name.en' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:80'],
            'name.*' => ['nullable', 'string', 'max:80'],
            'kind' => $kind === 'tiers' && $creating ? ['required', 'in:'.implode(',', Setup::TIER_KINDS)] : ['prohibited'],
            'sort_order' => $kind === 'levels' ? ['prohibited'] : ['sometimes', 'integer', 'min:0', 'max:9999'],
            'is_active' => $kind === 'levels' ? ['prohibited'] : ['sometimes', 'boolean'],
        ];
    }
}
