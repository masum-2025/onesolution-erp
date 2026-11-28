<?php

namespace App\Platform\Modules\Console;

use App\Platform\Modules\Generator\GenerationGap;
use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Modules\ModuleRegistry;
use Illuminate\Console\Command;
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

    public function handle(ModuleGenerator $generator): int
    {
        if ($this->laravel->environment('production')) {
            $this->error('Modules are generated on a developer machine, not in production.');

            return self::FAILURE;
        }
        $path = $this->argument('definition');
        $path = is_file($path) ? $path : base_path($path);
        try {
            $definition = ModuleDefinition::fromFile($path, $generator->icons(), $this->option('update') ? [] : $this->laravel->make(ModuleRegistry::class)->keys());
            if ($this->option('update')) {
                return $this->update($generator, $definition);
            }
            $plan = $generator->plan($definition);
            if ($plan['clashes'] !== []) {
                $this->error('These already exist (letter case ignored); nothing was written:');
                foreach ($plan['clashes'] as $clash) {
                    $this->line("  {$clash}");
                }

                return self::FAILURE;
            }

            $all = [...$plan['owned'], ...$plan['generated']];
            $this->info(($this->option('dry-run') ? 'Would write' : 'Writing').' '.count($all).' files for module "'.$definition->key().'":');
            foreach ($all as $file) {
                $this->line("  {$file}");
            }
            if ($this->option('dry-run')) {
                return self::SUCCESS;
            }

            $result = $generator->create($definition);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        $this->newLine();
        $this->info('Done. Change the module in the classes without "Base"; after changing blueprint.json run');
        $this->line("  php artisan make:erp-module Modules/{$definition->studly()}/blueprint.json --update");
        $this->info('Next:');
        foreach (ModuleGenerator::nextSteps($definition) as $step) {
            $this->line("  {$step}");
        }

        return self::SUCCESS;
    }

    private function update(ModuleGenerator $generator, ModuleDefinition $definition): int
    {
        $result = $generator->update($definition, (bool) $this->option('force'), (bool) $this->option('dry-run'));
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
}
