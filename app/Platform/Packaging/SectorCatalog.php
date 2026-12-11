<?php

namespace App\Platform\Packaging;

use InvalidArgumentException;
use LogicException;

/**
 * Every sector package. Its keys are the only valid sector keys.
 */
final class SectorCatalog
{
    /** The group of a package that names none. */
    public const GENERAL = 'general';

    /** @var array<string, SectorPackageDefinition> */
    private array $packages = [];

    /**
     * @param  list<array<string, mixed>>  $entries
     */
    public function __construct(array $entries)
    {
        foreach (array_values($entries) as $order => $entry) {
            $key = $entry['key'] ?? null;

            // "all" is the multi-sector demo's address ("/demo/all"), never a sector.
            if (! is_string($key) || ! preg_match('/^[a-z][a-z0-9_]{1,49}$/', $key) || $key === 'all' || isset($this->packages[$key])) {
                throw new LogicException('Every sector package needs a unique key like "school".');
            }

            foreach ($entry['rules'] ?? [] as $rule) {
                if (! is_string($rule['key'] ?? null) || ! array_key_exists('value', $rule)) {
                    throw new LogicException("Sector package [{$key}] has a rule without key or value.");
                }
            }

            $group = $entry['group'] ?? self::GENERAL;
            if (! is_string($group) || ! preg_match('/^[a-z][a-z0-9_]{1,49}$/', $group)) {
                throw new LogicException("Sector package [{$key}] has an invalid group.");
            }

            $this->packages[$key] = new SectorPackageDefinition(
                key: $key,
                modules: array_values($entry['modules'] ?? []),
                rules: array_values($entry['rules'] ?? []),
                roleTemplates: array_values($entry['role_templates'] ?? []),
                demoSeeder: $entry['demo_seeder'] ?? null,
                sortOrder: $order,
                group: $group,
            );
        }
    }

    public static function fromDataFile(): self
    {
        return new self(require database_path('seeders/data/sector-packages.php'));
    }

    /**
     * @return array<string, SectorPackageDefinition>
     */
    public function all(): array
    {
        return $this->packages;
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->packages);
    }

    /**
     * The sectors as people see them (SHOW-1), each with its categories (the package keys).
     *
     * @return array<string, list<string>>
     */
    public function groups(): array
    {
        $groups = [];
        foreach ($this->packages as $key => $package) {
            $groups[$package->group][] = $key;
        }

        return $groups;
    }

    public function groupLabel(string $group, ?string $locale = null): string
    {
        $key = "packaging.sector_groups.{$group}";
        $text = __($key, [], $locale);

        return $text === $key ? $group : $text;
    }

    public function has(?string $key): bool
    {
        return $key !== null && isset($this->packages[$key]);
    }

    public function get(string $key): SectorPackageDefinition
    {
        return $this->packages[$key] ?? throw new InvalidArgumentException("Unknown sector [{$key}].");
    }
}
