<?php

namespace Modules\NoCode\Console;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Console\Command;
use Modules\NoCode\Exceptions\NoCodeException;
use Modules\NoCode\Runtime\MoveToCode;

/**
 * VB-6d-2: after a promoted app's code module is deployed and migrated,
 * moves each company's records into it, one company at a time, all or none
 * (Runtime\MoveToCode). --dry-run only shows what would move and what stops
 * it. Safe to run again: a company already moved is skipped.
 */
class MoveAppToCode extends Command
{
    protected $signature = 'nocode:move-to-code
        {app : the app key (the code module has the same key)}
        {--org=* : only these companies (ULIDs); every company with an install when left out}
        {--dry-run : show what would move, write nothing}
        {--reason= : why (kept in the audit log); needed unless --dry-run}';

    protected $description = 'Move a promoted no-code app\'s records into its code module, company by company';

    public function handle(MoveToCode $mover): int
    {
        $app = (string) $this->argument('app');
        $dry = (bool) $this->option('dry-run');
        $reason = trim((string) $this->option('reason'));
        if (! $dry && mb_strlen($reason) < 3) {
            $this->error('Give the reason with --reason="…" (at least 3 characters), or use --dry-run.');

            return self::INVALID;
        }
        try {
            $definition = $mover->definition($app);
        } catch (NoCodeException $exception) {
            $this->error($exception->userMessage());

            return self::FAILURE;
        }

        $companies = $mover->companies($app);
        if ($this->option('org') !== []) {
            $companies = $companies->whereIn('id', (array) $this->option('org'))->values();
        }
        if ($companies->isEmpty()) {
            $this->info('No company has this app installed.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($companies as $company) {
            /** @var Organization $company */
            $name = $company->displayName()." ({$company->getKey()})";
            $preview = $mover->preview($company, $definition);
            if ($preview['moved']) {
                $this->line("{$name}: already moved, skipped.");

                continue;
            }
            if ($preview['problems'] !== []) {
                $failed++;
                $this->error("{$name}: not moved.");
                foreach ($preview['problems'] as $problem) {
                    $this->line("  - {$problem}");
                }

                continue;
            }
            $counts = self::counts($preview['counts']);
            if ($dry) {
                $this->line("{$name}: would move {$counts}.");

                continue;
            }
            try {
                $mover->move($company, $definition, $reason);
                $this->info("{$name}: moved {$counts}; the no-code app is switched off there.");
            } catch (NoCodeException $exception) {
                $failed++;
                $this->error("{$name}: {$exception->userMessage()}");
                foreach ($exception->problems() as $problem) {
                    $this->line("  - {$problem}");
                }
            }
        }
        if (! $dry && $failed < $companies->count()) {
            $this->line("Next: switch the module \"{$app}\" on for these companies, and give roles its permissions.");
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param  array<string, int>  $counts */
    private static function counts(array $counts): string
    {
        return implode(', ', array_map(fn (string $name, int $count) => "{$count} {$name}", array_keys($counts), $counts)) ?: 'nothing';
    }
}
