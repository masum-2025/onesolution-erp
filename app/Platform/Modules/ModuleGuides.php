<?php

namespace App\Platform\Modules;

use App\Platform\Packaging\SectorCatalog;
use Nwidart\Modules\Contracts\RepositoryInterface;

/**
 * The info guide of a module (SHOW-2b): what it does, how to start, its
 * permissions and the modules it works with. The text is in the module's
 * guide.php, in English only (agreed exception); permissions, needed modules
 * and sectors come from its manifest, so they are never written twice.
 * Holds no tenant data.
 */
class ModuleGuides
{
    private const LOCALE = 'en';

    public function __construct(
        private ModuleRegistry $registry,
        private RepositoryInterface $modules,
        private SectorCatalog $sectors,
    ) {}

    /**
     * @return array{key: string, name: string, has_guide: bool, summary: string, does: list<string>, start: list<string>, permissions: list<array{key: string, label: string}>, works_with: list<array{key: string, name: string, text: string|null, required: bool}>, sectors: list<string>}
     */
    public function for(string $key): array
    {
        $module = $this->registry->get($key);
        $text = $this->text($key);

        return [
            'key' => $key,
            'name' => $module->label(self::LOCALE),
            'has_guide' => $text !== null,
            'summary' => $text['summary'] ?? __($module->description, [], self::LOCALE),
            'does' => $text['does'] ?? [],
            'start' => $text['start'] ?? [],
            'permissions' => array_map(fn (string $permission) => [
                'key' => $permission,
                'label' => __($key.'::permissions.'.substr($permission, strlen($key) + 1), [], self::LOCALE),
            ], $module->permissions),
            'works_with' => $this->worksWith($module, $text['works_with'] ?? []),
            // Empty: for every sector.
            'sectors' => $module->sectors === ['*'] ? [] : array_map(
                fn (string $sector) => $this->sectors->has($sector) ? $this->sectors->get($sector)->label(self::LOCALE) : $sector,
                $module->sectors,
            ),
        ];
    }

    /**
     * The written part, or null when the module has none.
     *
     * @return array{summary: string, does: list<string>, start: list<string>, works_with: array<string, string>}|null
     */
    public function text(string $key): ?array
    {
        // The folder is found among the installed modules; a key never becomes a path.
        foreach ($this->modules->allEnabled() as $module) {
            if ($module->get('alias') === $key) {
                $file = $module->getPath().DIRECTORY_SEPARATOR.'guide.php';

                return is_file($file) ? require $file : null;
            }
        }

        return null;
    }

    /**
     * Needed modules first, then the others the guide names (those installed here).
     *
     * @param  array<string, string>  $texts
     * @return list<array{key: string, name: string, text: string|null, required: bool}>
     */
    private function worksWith(ModuleDefinition $module, array $texts): array
    {
        $keys = array_unique([...$module->requires, ...array_keys($texts)]);

        return array_map(fn (string $key) => [
            'key' => $key,
            'name' => $this->registry->get($key)->label(self::LOCALE),
            'text' => $texts[$key] ?? null,
            'required' => in_array($key, $module->requires, true),
        ], array_values(array_filter($keys, $this->registry->has(...))));
    }
}
