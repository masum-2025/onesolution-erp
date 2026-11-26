<?php

namespace App\Platform\Modules\Console;

use App\Platform\Modules\Generator\GenerationGap;
use App\Platform\Modules\Generator\ModuleChecker;
use App\Platform\Modules\ModuleRegistry;
use Illuminate\Console\Command;

/**
 * Checks modules against the platform's rules (ModuleChecker): no sector or
 * country in code, every text in English and Bangla, no money as a
 * fraction, no raw SQL. With no module named it checks the modules made
 * from a blueprint (the ones CI holds to it); --all checks every module,
 * to see what older modules still need. Reads only; fails on any problem.
 */
class CheckModule extends Command
{
    protected $signature = 'module:check {modules?* : Module folders, e.g. Fleet MemberDues}
        {--all : Every module, not only those made from a blueprint}';

    protected $description = 'Check modules for hardcoded sectors/countries, missing bn/en texts, float money and raw SQL';

    public function handle(ModuleRegistry $registry): int
    {
        $checker = ModuleChecker::forApp($registry);
        $folders = array_map('basename', glob(base_path('Modules/*'), GLOB_ONLYDIR) ?: []);
        $named = $this->argument('modules');
        $chosen = match (true) {
            $named !== [] => $named,
            (bool) $this->option('all') => $folders,
            default => array_values(array_filter($folders, fn (string $folder) => is_file(base_path("Modules/{$folder}/".GenerationGap::LOCK)))),
        };
        $keys = [];
        foreach ($registry->all() as $key => $module) {
            $keys[strtolower(str_replace('_', '', $key))] = $key;
        }

        $failed = 0;
        foreach ($chosen as $folder) {
            $files = ModuleChecker::read(base_path(), $folder);
            if ($files === []) {
                $this->error("{$folder}: no such module folder.");
                $failed++;

                continue;
            }
            $key = $keys[strtolower($folder)] ?? strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $folder));
            $problems = $checker->check($key, $files);
            if ($problems === []) {
                $this->info("{$folder}: OK");

                continue;
            }
            $failed++;
            $this->error("{$folder}: ".count($problems).' problem(s)');
            $this->line(ModuleChecker::describe($problems));
        }
        if ($chosen === []) {
            $this->info('No module made from a blueprint yet (use --all or name modules).');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
