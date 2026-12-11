<?php

namespace App\Platform\Release\Console;

use App\Platform\Audit\AuditLogger;
use App\Platform\Install\Installation;
use App\Platform\Release\UpgradeSteps;
use App\Platform\Release\Version;
use Illuminate\Console\Command;
use Throwable;

/**
 * Brings the database up to the code on disk after a new release zip was
 * uploaded (docs/ops/release.md). Terminal or cron only: there is no web route.
 *
 * Order: refuse a downgrade -> backup -> maintenance mode -> migrations and
 * syncs -> back online -> record the version + audit. A failed step leaves the
 * site in maintenance mode so nobody works on a half-upgraded database.
 */
class AppUpgrade extends Command
{
    protected $signature = 'app:upgrade
        {--no-backup : Skip the backup (only when you made one yourself)}
        {--force : Run the steps even when the version did not change}';

    protected $description = 'Upgrade the database to the installed release (after uploading a new version)';

    public function handle(Installation $installation, UpgradeSteps $steps, AuditLogger $audit): int
    {
        if ($installation->pending()) {
            $this->error(__('release.upgrade.not_installed'));

            return self::FAILURE;
        }

        $code = Version::current(base_path());
        if ($code === null) {
            $this->error(__('release.upgrade.no_version_file'));

            return self::FAILURE;
        }

        $from = $installation->installedVersion();
        $installed = $from !== null && Version::isValid($from) ? Version::parse($from) : null;
        if ($installed !== null && $installed->greaterThan($code)) {
            $this->error(__('release.upgrade.downgrade', ['installed' => $installed, 'code' => $code]));

            return self::FAILURE;
        }
        if ($installed !== null && $installed->compare($code) === 0 && ! $this->option('force')) {
            $this->info(__('release.upgrade.up_to_date', ['version' => $code]));

            return self::SUCCESS;
        }

        $this->info(__('release.upgrade.starting', ['from' => $from ?? '?', 'to' => $code]));

        if ($this->option('no-backup')) {
            $this->warn(__('release.upgrade.backup_skipped'));
        } elseif ($steps->backup() !== self::SUCCESS) {
            $this->error(__('release.upgrade.backup_failed'));
            $this->line(trim($steps->output()));

            return self::FAILURE;
        } else {
            $this->line(__('release.upgrade.backup_done'));
        }

        $steps->down();
        foreach ($steps->steps() as [$command, $parameters]) {
            if (! $steps->has($command)) {
                continue;
            }
            $this->line("→ {$command}");
            try {
                $exit = $steps->run($command, $parameters);
            } catch (Throwable $exception) {
                $exit = self::FAILURE;
                $this->line(class_basename($exception).': '.$exception->getMessage());
            }
            if ($exit !== self::SUCCESS) {
                $this->line(trim($steps->output()));
                $this->error(__('release.upgrade.step_failed', ['step' => $command]));
                $audit->record('app.upgrade_failed', old: ['version' => $from], new: ['version' => (string) $code, 'step' => $command]);

                return self::FAILURE;
            }
        }
        $steps->up();

        $installation->recordVersion((string) $code);
        $audit->record('app.upgraded', old: ['version' => $from], new: ['version' => (string) $code]);
        $this->info(__('release.upgrade.done', ['version' => $code]));

        // Online again: these only warn when they fail (the live demos, for one).
        foreach ($steps->afterOnline() as [$command, $parameters]) {
            if (! $steps->has($command)) {
                continue;
            }
            $this->line("→ {$command}");
            try {
                $exit = $steps->run($command, $parameters);
            } catch (Throwable $exception) {
                $exit = self::FAILURE;
                $this->line(class_basename($exception).': '.$exception->getMessage());
            }
            if ($exit !== self::SUCCESS) {
                $this->line(trim($steps->output()));
                $this->warn(__('release.upgrade.after_failed', ['step' => $command]));
            }
        }

        return self::SUCCESS;
    }
}
