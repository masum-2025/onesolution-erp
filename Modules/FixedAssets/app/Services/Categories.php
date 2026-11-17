<?php

namespace Modules\FixedAssets\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\FixedAssets\Exceptions\FixedAssetsException;
use Modules\FixedAssets\Models\Category;

/**
 * The company's kinds of asset and how each loses value. "Add the usual
 * ones" adds the kinds of the rule fixed_assets.default_categories the
 * company lacks. Changing a category changes only assets registered after;
 * switched off, never removed (assets keep pointing at it).
 */
class Categories
{
    /** The cost posting keys a category may use (declared in the manifest). */
    public const COST_KEYS = ['fixed_assets.furniture', 'fixed_assets.equipment', 'fixed_assets.vehicles', 'fixed_assets.buildings'];

    public function __construct(
        private Place $place,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /** @return Collection<int, Category> */
    public function of(Organization $company, bool $activeOnly = false): Collection
    {
        return $this->place->query(Category::class, $company)->when($activeOnly, fn ($query) => $query->where('is_active', true))->orderBy('code')->get();
    }

    /** @param  array<string, mixed>  $data */
    public function save(Organization $company, ?Category $category, array $data, User $actor): Category
    {
        if ($category !== null && $category->version !== (int) $data['base_version']) {
            throw FixedAssetsException::versionConflict(['version' => $category->version]);
        }
        $code = isset($data['code']) ? strtoupper(trim((string) $data['code'])) : null;
        if ($code !== null && $this->place->query(Category::class, $company)->where('code', $code)
            ->when($category !== null, fn ($query) => $query->whereKeyNot($category->getKey()))->exists()) {
            throw FixedAssetsException::categoryCodeTaken();
        }

        return $this->place->transaction($company, function () use ($company, $category, $data, $code, $actor) {
            $row = $category ?? $this->place->query(Category::class, $company)->make(['organization_id' => $company->getKey(), 'method' => $this->defaultMethod($company)]);
            $old = $row->exists ? $this->snapshot($row) : [];
            $row->fill(array_intersect_key($data, array_flip(['method', 'life_months', 'rate_bp', 'residual_bp', 'cost_key', 'is_active'])));
            if ($code !== null) {
                $row->code = $code;
            }
            if (isset($data['name'])) {
                $row->putTexts('name', array_filter((array) $data['name'], fn ($text) => is_string($text) && trim($text) !== ''));
            }
            $row->version = $row->exists ? $row->version + 1 : 1;
            $row->save();
            $this->audit->record($old === [] ? 'fixed_assets.category_added' : 'fixed_assets.category_changed', $row, old: $old, new: $this->snapshot($row), actor: $actor, organizationId: $company->getKey());

            return $row;
        });
    }

    /** The usual kinds the company does not have yet; how many were added. */
    public function addDefaults(Organization $company, User $actor): int
    {
        $have = $this->of($company)->pluck('code')->all();
        $added = 0;
        foreach ((array) $this->rules->get('fixed_assets.default_categories', $this->contexts->forOrganization($company)) as $entry) {
            $code = strtoupper((string) ($entry['code'] ?? ''));
            if ($code === '' || in_array($code, $have, true) || ! in_array($entry['cost_key'] ?? '', self::COST_KEYS, true)) {
                continue;
            }
            $this->save($company, null, [
                'code' => $code, 'name' => (array) ($entry['name'] ?? []), 'method' => $entry['method'] ?? 'straight_line',
                'life_months' => $entry['life_months'] ?? null, 'rate_bp' => $entry['rate_bp'] ?? null, 'residual_bp' => 0, 'cost_key' => $entry['cost_key'],
            ], $actor);
            $added++;
        }

        return $added;
    }

    public function defaultMethod(Organization $company): string
    {
        return (string) $this->rules->get('fixed_assets.depreciation_method', $this->contexts->forOrganization($company));
    }

    /** @return array<string, mixed> */
    private function snapshot(Category $category): array
    {
        return [
            'code' => $category->code, 'name' => $category->texts('name'), 'method' => $category->method, 'life_months' => $category->life_months,
            'rate_bp' => $category->rate_bp, 'residual_bp' => $category->residual_bp, 'cost_key' => $category->cost_key, 'is_active' => $category->is_active,
        ];
    }
}
