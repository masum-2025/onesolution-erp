<?php

namespace App\Platform\Modules\Console;

use App\Platform\Modules\Generator\ModuleFiles;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Reads a generated module back to its blueprint (JSON): the module's own
 * blueprint.json, or for a module made before blueprints (Fleet, Pharmacy
 * …) its definition file turned into the same blueprint. Says which
 * generated files were changed by hand and whether blueprint.json holds
 * changes not generated yet. Writes nothing in the module.
 */
class ModuleBlueprint extends Command
{
    protected $signature = 'module:blueprint {module : Module folder or key, e.g. Fleet or service_desk}
        {--out= : Write the blueprint to this file instead of printing it}';

    protected $description = 'Read a generated module back to its JSON blueprint';

    public function handle(): int
    {
        $source = (string) @file_get_contents(resource_path('js/lib/icons.js'));
        preg_match_all("/^\s+'?([a-z][a-z-]*)'?\s*:/m", $source, $matches);
        try {
            $read = (new ModuleFiles(base_path(), array_values(array_unique($matches[1]))))->blueprintOf($this->argument('module'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $json = json_encode($read['blueprint'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        if ($out = $this->option('out')) {
            $out = str_contains($out, ':') || str_starts_with($out, '/') ? $out : base_path($out);
            if (! is_dir(dirname($out))) {
                mkdir(dirname($out), 0775, true);
            }
            file_put_contents($out, $json);
            $this->info("Blueprint (from {$read['from']}) written to {$out}.");
        } else {
            $this->line($json);
        }
        if (! $read['gap']) {
            $this->warn("Made before blueprints (from {$read['from']}): --update cannot rewrite this module; use the blueprint to start a new one or as a record.");
        }
        foreach ($read['changed'] as $file) {
            $this->warn("Changed by hand (the next --update stops on it): {$file}");
        }
        if ($read['pending']) {
            $this->warn('blueprint.json has changes not generated yet: run make:erp-module '.$read['from'].' --update.');
        }

        return self::SUCCESS;
    }
}
