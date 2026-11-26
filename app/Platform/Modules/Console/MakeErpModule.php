<?php

namespace App\Platform\Modules\Console;

use App\Platform\Modules\Generator\GenerationGap;
use App\Platform\Modules\Generator\ModuleChecker;
use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleFiles;
use App\Platform\Modules\Generator\ModuleWriter;
use App\Platform\Modules\ModuleRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;

/**
 * Makes a business module from a definition file (see
 * database/module-definitions/fleet.php): backend, screens, texts in English and
 * Bangla, and tests, following the platform's rules. Never overwrites: a
 * file that exists, even differing only in letter case (Windows), stops it
 * before anything is written. --dry-run lists what it would write.
 *
 * --update brings a module made this way in line with its changed blueprint
 * (Modules/{Name}/blueprint.json): only the generator's files are rewritten
 * (app/Generated, generated/, texts, the module's test), the developer's
 * classes are kept, and a migration only adds (GenerationGap, ModuleFiles).
 * Code generation is for local and dev: refused in production.
 */
class MakeErpModule extends Command
{
    protected $signature = 'make:erp-module {definition : Path to the definition file or blueprint}
        {--dry-run : List the files without writing them}
        {--update : Rewrite only the generated part of a module made with blueprint.json}
        {--force : With --update, rewrite generated files even when changed by hand}';

    protected $description = 'Make a business module (backend, screens, texts, tests) from a definition file';

    public function handle(ModuleRegistry $registry): int
    {
        if ($this->laravel->environment('production')) {
            $this->error('Modules are generated on a developer machine, not in production.');

            return self::FAILURE;
        }
        $path = $this->argument('definition');
        $path = is_file($path) ? $path : base_path($path);
        $files = new ModuleFiles(base_path(), $this->icons(), fn (array $written) => $this->format($written), ModuleChecker::forApp($registry));
        try {
            $definition = ModuleDefinition::fromFile($path, $this->icons(), $this->option('update') ? [] : $registry->keys());
            if ($this->option('update')) {
                return $this->update($files, $definition);
            }
            $plan = $files->plan($definition);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $all = $plan['owned'] + $plan['generated'];
        $clashes = $files->clashes([...array_keys($all), "Modules/{$definition->studly()}"]);
        if ($clashes !== []) {
            $this->error('These already exist (letter case ignored); nothing was written:');
            foreach (array_unique($clashes) as $clash) {
                $this->line("  {$clash}");
            }

            return self::FAILURE;
        }

        $this->info(($this->option('dry-run') ? 'Would write' : 'Writing').' '.count($all).' files for module "'.$definition->key().'":');
        foreach (array_keys($all) as $file) {
            $this->line("  {$file}");
        }
        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $files->create($definition, $plan);
        $this->addStatus($definition->studly());
        $this->addPrice($definition->key());
        file_put_contents(base_path('README.md'), (new ModuleWriter($definition))->readme(), FILE_APPEND);

        $this->newLine();
        $this->info('Done. Change the module in the classes without "Base"; after changing blueprint.json run');
        $this->line("  php artisan make:erp-module Modules/{$definition->studly()}/blueprint.json --update");
        $this->info('Next:');
        $this->line('  composer dump-autoload');
        $this->line('  php artisan rules:sync && php artisan access:sync && php artisan addons:sync-prices');
        $this->line('  php artisan migrate');
        $this->line("  php artisan test tests/Feature/{$definition->studly()}");
        $this->line('  php artisan security:endpoints --write && npm run build');

        return self::SUCCESS;
    }

    private function update(ModuleFiles $files, ModuleDefinition $definition): int
    {
        $result = $files->update($definition, (bool) $this->option('force'), (bool) $this->option('dry-run'));
        $verb = $this->option('dry-run') ? 'Would' : 'Did';
        $this->info("{$verb} rewrite ".count($result['written']).' generated files of "'.$definition->key().'" (app/Generated, '.dirname(GenerationGap::LOCK).'/, texts, test).');
        if ($result['added'] !== []) {
            $this->info("{$verb} add (yours from now on):");
            foreach ($result['added'] as $file) {
                $this->line("  {$file}");
            }
        }
        foreach ($result['removed'] as $file) {
            $this->line("  removed (no longer generated): {$file}");
        }
        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }
        $this->line($result['migration'] === null ? 'No database change.' : 'Then: php artisan migrate (the new migration only adds).');

        return self::SUCCESS;
    }

    /**
     * The project's code style on what was written (imports in order, nothing unused).
     *
     * @param  list<string>  $written
     */
    private function format(array $written): void
    {
        $php = array_values(array_filter($written, fn (string $file) => str_ends_with($file, '.php')));
        if ($php !== [] && is_file(base_path('vendor/bin/pint'))) {
            Process::path(base_path())->run([PHP_BINARY, 'vendor/bin/pint', ...$php]);
        }
    }

    /** @return list<string> Icon names the menu knows (resources/js/lib/icons.js). */
    private function icons(): array
    {
        $source = (string) @file_get_contents(resource_path('js/lib/icons.js'));
        preg_match_all("/^\s+'?([a-z][a-z-]*)'?\s*:/m", $source, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** Switched on in modules_statuses.json (nwidart's list of modules to load). */
    private function addStatus(string $studly): void
    {
        $file = base_path('modules_statuses.json');
        $statuses = json_decode((string) @file_get_contents($file), true) ?: [];
        $statuses[$studly] = true;
        file_put_contents($file, json_encode($statuses, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    /**
     * Every module is for sale in the add-on store: a placeholder price (the
     * small modules' tier) goes into the price data file, for the platform to
     * change on its Add-ons page. Nothing is written unless the file's marker
     * is there exactly once and the module has no price yet.
     */
    private function addPrice(string $key): void
    {
        $file = database_path('seeders/data/addon-prices.php');
        $marker = "    // New modules (make:erp-module adds them here).\n";
        $source = (string) @file_get_contents($file);
        if (substr_count($source, $marker) !== 1 || str_contains($source, "    '{$key}' => [")) {
            $this->warn("Add a price for \"{$key}\" to database/seeders/data/addon-prices.php (every module is sold in the add-on store).");

            return;
        }
        file_put_contents($file, str_replace($marker, $marker."    '{$key}' => [50000, 30000, 500, 300],\n", $source));
    }
}
