<?php

namespace Modules\FixedAssets\Http\Requests;

use Modules\FixedAssets\Models\Category;
use Modules\FixedAssets\Services\Categories;

/** Adding or changing a kind of asset. */
class CategoryRequest extends FixedAssetsRequest
{
    protected function digitFields(): array
    {
        return ['life_months', 'rate_bp', 'residual_bp'];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $need = $creating ? 'required' : 'sometimes';

        return [
            'code' => [$need, 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => [$need, 'array:'.$this->locales()],
            'name.en' => [$creating ? 'required' : 'required_with:name', 'string', 'min:2', 'max:100'],
            'name.*' => ['nullable', 'string', 'max:100'],
            'method' => ['sometimes', 'in:'.implode(',', Category::METHODS)],
            'life_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1200'],
            'rate_bp' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'residual_bp' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'cost_key' => [$need, 'in:'.implode(',', Categories::COST_KEYS)],
            'is_active' => ['sometimes', 'boolean'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
