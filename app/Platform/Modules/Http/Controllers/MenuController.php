<?php

namespace App\Platform\Modules\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Access\AccessResolver;
use App\Platform\Access\Services\RoleService;
use App\Platform\Modules\Contracts\MenuSource;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Modules\PageAccess;
use App\Platform\Tenancy\Context\CurrentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * Navigation for the current organization: only enabled modules the person
 * holds at least one permission of appear, grouped in sections, with the
 * sub-pages and "New" actions their permissions allow. (Hiding a menu entry
 * is never the protection: routes use module:{key} and permission checks.)
 *
 * Entries fit the organization's sector: one may show only in some sectors
 * and take the sector's own name (a university's "Semesters and sections").
 */
class MenuController extends Controller
{
    public function __invoke(CurrentContext $context, ModuleRegistry $registry, ModuleResolver $resolver, AccessResolver $access, RoleService $roles): JsonResponse
    {
        $resolved = $resolver->resolveAll($context->organization());
        $held = $access->held();
        $sector = $roles->sectorOf($context->organization());
        $allows = fn (array $entry) => PageAccess::allows($entry, $held, $sector);
        $label = fn (array $entry) => __($sector !== null && isset($entry['sector_labels'][$sector]) ? $entry['sector_labels'][$sector] : $entry['label']);
        // Read-only and export-only organizations create nothing.
        $canCreate = $context->mode() === CurrentContext::MODE_NORMAL;
        $items = [];
        $actions = [];
        // EDU-0: children joining a menu group, keyed by group; the order keeps module order, then manifest order.
        $joined = [];
        $groups = $registry->menuGroups();
        // A module may serve many sectors: it joins a group only where the group fits (the group's
        // sectors, else its owner module's) and the owner module is on; elsewhere it keeps its own entry.
        $groupFits = function (string $groupKey) use ($groups, $registry, $resolved, $sector): bool {
            $owner = $groups[$groupKey]['owner'];
            $sectors = $groups[$groupKey]['sectors'] ?? $registry->get($owner)->sectors;

            return $resolved[$owner]->enabled
                && (in_array('*', $sectors, true) || ($sector !== null && in_array($sector, $sectors, true)));
        };

        foreach ($registry->all() as $key => $module) {
            if (! $resolved[$key]->enabled || array_intersect($module->permissions, $held) === []) {
                continue;
            }

            $first = true;
            foreach ($module->menu as $item) {
                if (! $allows($item)) {
                    continue;
                }
                // The module's first entry opens with its dashboard and ends with its settings (UI-1b);
                // further entries (e.g. Accounting's Sales and Purchases) list only their own screens.
                $withEnds = $first;
                $first = false;

                // In a group the entry has no line of its own: each child goes to its group, and the
                // module's settings to the settings group of the same owner. (No dashboard line there.)
                $groupKeys = array_filter([$item['group'] ?? null, ...array_column($item['children'] ?? [], 'group')]);
                if ($groupKeys !== [] && collect($groupKeys)->every($groupFits)) {
                    $owner = null;
                    // An entry without sub-pages joins as one line.
                    foreach (array_filter(($item['children'] ?? []) ?: [$item], $allows) as $child) {
                        $group = $child['group'] ?? $item['group'];
                        $owner ??= $groups[$group]['owner'];
                        $joined[$group][] = ['module' => $key, 'key' => $child['key'], 'label' => $label($child), 'route' => $child['route']];
                    }
                    $owner ??= isset($item['group']) ? $groups[$item['group']]['owner'] : null;
                    $settings = $withEnds && $owner !== null ? collect($groups)->first(fn (array $g) => $g['owner'] === $owner && ($g['settings'] ?? false)) : null;
                    if ($settings !== null) {
                        $joined[$settings['key']][] = ['module' => $key, 'key' => 'settings', 'label' => $module->label(), 'route' => "/m/{$key}/settings"];
                    }

                    continue;
                }

                $section = $item['section'] ?? $module->category;
                $items[] = [
                    'module' => $key,
                    'key' => $item['key'],
                    'label' => $label($item),
                    'route' => $item['route'],
                    'icon' => $item['icon'] ?? null,
                    'order' => $item['order'],
                    'section' => $section,
                    'section_label' => $this->sectionLabel($section),
                    'children' => [
                        ...($withEnds && ($item['dashboard'] ?? true) ? [['key' => 'dashboard', 'label' => __('modules.menu.dashboard'), 'route' => "/m/{$key}"]] : []),
                        ...array_map(fn (array $child) => [
                            'key' => $child['key'],
                            'label' => $label($child),
                            'route' => $child['route'],
                        ], array_values(array_filter($item['children'] ?? [], $allows))),
                        ...($withEnds ? [['key' => 'settings', 'label' => __('modules.menu.settings'), 'route' => "/m/{$key}/settings"]] : []),
                    ],
                ];
            }

            foreach ($canCreate ? $module->quickActions : [] as $action) {
                if ($allows($action)) {
                    $actions[] = [
                        'module' => $key,
                        'key' => $action['key'],
                        'label' => $label($action),
                        'route' => $action['route'],
                        'icon' => $action['icon'] ?? null,
                    ];
                }
            }
        }

        // VB-5c: entries a module makes from its own data (e.g. installed no-code apps), only while it is on.
        foreach (app()->tagged(MenuSource::TAG) as $source) {
            if (! ($resolved[$source->module()]->enabled ?? false)) {
                continue;
            }
            foreach ($source->items($context->organization(), $held) as $item) {
                $section = $item['section'] ?? 'business';
                $items[] = [...$item, 'module' => $source->module(), 'section' => $section, 'section_label' => $this->sectionLabel($section)];
            }
        }

        // A group shows only with something in it, and only where its sector fits.
        foreach ($joined as $groupKey => $children) {
            $group = $groups[$groupKey];
            if (! $allows($group)) {
                continue;
            }
            $section = $group['section'] ?? $registry->get($group['owner'])->category;
            $items[] = [
                'module' => $group['owner'],
                'key' => $groupKey,
                'label' => $label($group),
                'route' => $children[0]['route'],
                'icon' => $group['icon'] ?? null,
                'order' => $group['order'],
                'section' => $section,
                'section_label' => $this->sectionLabel($section),
                'group' => true,
                'children' => $children,
            ];
        }

        usort($items, fn (array $a, array $b) => [$a['order'], $a['key']] <=> [$b['order'], $b['key']]);

        return response()->json(['data' => $items, 'quick_actions' => $actions]);
    }

    private function sectionLabel(string $section): string
    {
        return Lang::has("modules.sections.{$section}") ? __("modules.sections.{$section}") : Str::headline($section);
    }
}
