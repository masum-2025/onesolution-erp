<?php

namespace App\Platform\Modules\Generator;

use App\Platform\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;

/**
 * Makes or updates a module from a blueprint, the same way for the
 * make:erp-module command and the Studio (VB-3): checks the definition, runs
 * the checker on the output, writes nothing on a clash or a problem, and
 * then switches the module on in modules_statuses.json, gives it a
 * placeholder add-on price and adds its README section. Code generation is
 * for local and dev: refused in production by every caller.
 */
final class ModuleGenerator
{
    public function __construct(private string $root, private ModuleRegistry $registry) {}

    public function root(): string
    {
        return $this->root;
    }

    /** @return list<string> Icon names the menu knows (resources/js/lib/icons.js). */
    public function icons(): array
    {
        $source = (string) @file_get_contents(resource_path('js/lib/icons.js'));
        preg_match_all("/^\s+'?([a-z][a-z-]*)'?\s*:/m", $source, $matches);

        return array_values(array_unique($matches[1]));
    }

    public function files(): ModuleFiles
    {
        return new ModuleFiles($this->root, $this->icons(), fn (array $written) => $this->format($written), ModuleChecker::forApp($this->registry));
    }

    /**
     * Whether the module is in the code, made from a blueprint with --update
     * support (its lock file): then only an update applies. A hand-written or
     * older module of that key is no such module (its key is taken).
     */
    public function updatable(string $key): bool
    {
        return is_file($this->root.'/Modules/'.self::studly($key).'/'.GenerationGap::LOCK);
    }

    /**
     * The blueprint checked for a first make or an update.
     *
     * @param  array<string, mixed>  $data
     */
    public function definition(array $data, bool $update): ModuleDefinition
    {
        return ModuleDefinition::fromArray($data, $this->icons(), $update ? [] : $this->registry->keys());
    }

    /**
     * Every problem of a blueprint, as the generator would refuse it: the
     * definition's own, then (when it is fine) the checker's on the code it
     * would write.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public function problems(array $data, bool $update): array
    {
        $problems = ModuleDefinition::problemsOf($data, $this->icons(), $update ? [] : $this->registry->keys());
        // A module it needs must be in the code (the definition only checks the key's spelling).
        foreach ((array) ($data['requires'] ?? []) as $index => $required) {
            if (is_string($required) && ! $this->registry->has($required)) {
                $problems[] = "requires.{$index}: no module \"{$required}\" is in the code.";
            }
        }
        if ($problems !== []) {
            return $problems;
        }
        $definition = $this->definition($data, $update);
        $plan = (new GenerationGap($definition->studly()))->split((new ModuleWriter($definition))->files());
        $files = $plan['owned'] + $plan['generated'];

        return array_map(
            fn (array $problem) => "code: {$problem['file']}".($problem['line'] > 0 ? ":{$problem['line']}" : '')." [{$problem['check']}] {$problem['message']}",
            ModuleChecker::forApp($this->registry)->check($definition->key(), $files),
        );
    }

    /**
     * The files a first make would write, and those already there (letter case ignored).
     *
     * @return array{generated: list<string>, owned: list<string>, clashes: list<string>}
     */
    public function plan(ModuleDefinition $definition): array
    {
        $files = $this->files();
        $plan = $files->plan($definition);
        $all = $plan['owned'] + $plan['generated'];

        return [
            'generated' => array_keys($plan['generated']),
            'owned' => array_keys($plan['owned']),
            'clashes' => array_values(array_unique($files->clashes([...array_keys($all), "Modules/{$definition->studly()}"]))),
        ];
    }

    /**
     * A first make: every file written, or none (a clash or a problem throws first).
     *
     * @return array{written: list<string>, warnings: list<string>}
     */
    public function create(ModuleDefinition $definition): array
    {
        $files = $this->files();
        $plan = $files->plan($definition);
        $all = $plan['owned'] + $plan['generated'];
        $clashes = $files->clashes([...array_keys($all), "Modules/{$definition->studly()}"]);
        if ($clashes !== []) {
            throw new InvalidArgumentException("These already exist (letter case ignored); nothing was written:\n  ".implode("\n  ", array_unique($clashes)));
        }

        $files->create($definition, $plan);
        $this->addStatus($definition->studly());
        $warnings = $this->addPrice($definition->key());
        file_put_contents($this->root.'/README.md', (new ModuleWriter($definition))->readme(), FILE_APPEND);

        return ['written' => array_keys($all), 'warnings' => $warnings];
    }

    /**
     * @return array{written: list<string>, added: list<string>, removed: list<string>, migration: ?string, warnings: list<string>}
     */
    public function update(ModuleDefinition $definition, bool $force, bool $dryRun): array
    {
        return $this->files()->update($definition, $force, $dryRun);
    }

    /** The commands to run after a first make. @return list<string> */
    public static function nextSteps(ModuleDefinition $definition): array
    {
        return [
            'composer dump-autoload',
            'php artisan rules:sync && php artisan access:sync && php artisan addons:sync-prices',
            'php artisan migrate',
            "php artisan test tests/Feature/{$definition->studly()}",
            'php artisan security:endpoints --write && npm run build',
        ];
    }

    public static function studly(string $key): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $key)));
    }

    /**
     * The project's code style on what was written (imports in order, nothing unused).
     *
     * @param  list<string>  $written
     */
    private function format(array $written): void
    {
        $php = array_values(array_filter($written, fn (string $file) => str_ends_with($file, '.php')));
        if ($php !== [] && is_file(base_path('vendor/bin/pint')) && $this->root === base_path()) {
            Process::path(base_path())->run([PHP_BINARY, 'vendor/bin/pint', ...$php]);
        }
    }

    /** Switched on in modules_statuses.json (nwidart's list of modules to load). */
    private function addStatus(string $studly): void
    {
        $file = $this->root.'/modules_statuses.json';
        $statuses = json_decode((string) @file_get_contents($file), true) ?: [];
        $statuses[$studly] = true;
        file_put_contents($file, json_encode($statuses, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    /**
     * Every module is for sale in the add-on store: a placeholder price (the
     * small modules' tier) goes into the price data file, for the platform to
     * change on its Add-ons page. Nothing is written unless the file's marker
     * is there exactly once and the module has no price yet.
     *
     * @return list<string> Warnings.
     */
    private function addPrice(string $key): array
    {
        $file = $this->root.'/database/seeders/data/addon-prices.php';
        $marker = "    // New modules (make:erp-module adds them here).\n";
        $source = (string) @file_get_contents($file);
        if (substr_count($source, $marker) !== 1 || str_contains($source, "    '{$key}' => [")) {
            return ["Add a price for \"{$key}\" to database/seeders/data/addon-prices.php (every module is sold in the add-on store)."];
        }
        file_put_contents($file, str_replace($marker, $marker."    '{$key}' => [50000, 30000, 500, 300],\n", $source));

        return [];
    }
}
