<?php

namespace App\Platform\Marketing\Services;

use App\Platform\Marketing\Models\Site;
use App\Platform\Packaging\SectorCatalog;

/**
 * Which sectors and live demos a company website shows (SHOW-1). A sector is
 * a group of the sector catalogue (education) with its categories (school,
 * college…). Off only hides: no demo company and no content is removed.
 */
class SectorSwitches
{
    private const DEMO = 'app:/demo/';

    public function __construct(private SectorCatalog $sectors) {}

    /** @param  string|null  $group  Null: about no sector in particular, always shown. */
    public function sectorOn(Site $site, ?string $group): bool
    {
        return $group === null || $site->sectors === null || in_array($group, $site->sectors, true);
    }

    /** Whether a site shows the demo of a category ("school"); one the catalogue does not know follows the demo switch only. */
    public function demoOn(Site $site, string $category): bool
    {
        return $site->demos_on && $this->sectorOn($site, $this->sectors->has($category) ? $this->sectors->get($category)->group : null);
    }

    /** The platform's own demos ("/demo/{product}"): as its website says; open while it has no website. */
    public function demoOpen(string $category): bool
    {
        $site = Site::query()->whereHas('partner', fn ($query) => $query->where('is_house', true))->first();

        return $site === null || $this->demoOn($site, $category);
    }

    /**
     * A cards section's items: sectors that are off left out, links to closed demos dropped.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function cards(Site $site, array $items): array
    {
        $shown = array_filter($items, fn (array $item) => $this->sectorOn($site, $item['sector'] ?? null));

        return array_values(array_map(function (array $item) use ($site) {
            $url = (string) ($item['url'] ?? '');
            if (str_starts_with($url, self::DEMO) && ! $this->demoOn($site, (string) strtok(substr($url, strlen(self::DEMO)), '/?#'))) {
                $item['url'] = null;
            }

            return $item;
        }, $shown));
    }

    /** @return list<array{key: string, name: string, categories: list<array{key: string, name: string}>}> */
    public function choices(): array
    {
        return collect($this->sectors->groups())->map(fn (array $categories, string $group) => [
            'key' => $group,
            'name' => $this->sectors->groupLabel($group),
            'categories' => array_map(fn (string $key) => ['key' => $key, 'name' => $this->sectors->get($key)->label()], $categories),
        ])->values()->all();
    }
}
