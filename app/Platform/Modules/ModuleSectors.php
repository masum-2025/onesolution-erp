<?php

namespace App\Platform\Modules;

use App\Platform\Packaging\SectorCatalog;

/**
 * The sectors people pick a module by (SHOW-3): education, healthcare...,
 * each covering its categories (school, hospital...). From the sector
 * packages and the module's manifest, so a new sector needs no code.
 */
class ModuleSectors
{
    public function __construct(private SectorCatalog $catalog) {}

    /**
     * @return list<array{key: string, label: string}>
     */
    public function options(): array
    {
        return array_map(
            fn (string $group) => ['key' => $group, 'label' => $this->catalog->groupLabel($group)],
            array_keys($this->catalog->groups()),
        );
    }

    /**
     * What a module list is filtered and searched by: its sectors (empty: for
     * every sector) and the words it is also found by (its English name, its
     * sectors and their categories, in the reader's language and in English).
     *
     * @return array{sectors: list<string>, keywords: string}
     */
    public function describe(ModuleDefinition $module): array
    {
        $groups = [];
        $words = [$module->label('en')];

        foreach (in_array('*', $module->sectors, true) ? [] : $module->sectors as $sector) {
            if (! $this->catalog->has($sector)) {
                continue;
            }
            $package = $this->catalog->get($sector);
            $groups[] = $package->group;
            array_push($words, $package->label(), $package->label('en'), $this->catalog->groupLabel($package->group), $this->catalog->groupLabel($package->group, 'en'));
        }

        return ['sectors' => array_values(array_unique($groups)), 'keywords' => implode(' ', array_unique($words))];
    }
}
