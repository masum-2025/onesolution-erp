<?php

namespace App\Platform\Release\Console;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * RELEASE-2: writes "database/install.sql" for a release: every table and the
 * base data (rules, permissions, plans, countries, the house partner), no
 * people. On a shared host whose web requests stop too early to build ~170
 * migrations, the owner imports it in phpMyAdmin and the installer then only
 * adds what is left (nothing to migrate) and the owner account.
 *
 * A release tool, MySQL only (what shared hosts offer): it builds a throwaway
 * database next to the configured one with the configured account, dumps it
 * with mysqldump and drops it. PostgreSQL installs use the normal installer.
 */
class ReleaseSql extends Command
{
    protected $signature = 'release:sql
        {--out= : The file to write (default: database/install.sql)}
        {--mysqldump= : The mysqldump program (default: env MYSQLDUMP or "mysqldump")}';

    protected $description = 'Write database/install.sql (all tables + base data, no users) for hosts that cannot run the migrations';

    private const CONNECTION = 'release_sql';

    public function handle(): int
    {
        $default = (string) config('database.default');
        $base = (array) config("database.connections.{$default}");
        if (($base['driver'] ?? null) !== 'mysql') {
            $this->error(__('release.sql.mysql_only'));

            return self::FAILURE;
        }
        $name = $base['database'].'_installsql';
        $out = $this->option('out') ?: database_path('install.sql');

        try {
            DB::connection($default)->statement("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            config(['database.connections.'.self::CONNECTION => [...$base, 'database' => $name], 'database.default' => self::CONNECTION]);
            DB::purge(self::CONNECTION);

            $this->line(__('release.sql.step_tables'));
            Artisan::call('migrate', ['--force' => true, '--database' => self::CONNECTION]);
            $this->line(__('release.sql.step_data'));
            foreach (DatabaseSeeder::BASE as $seeder) {
                Artisan::call('db:seed', ['--class' => $seeder, '--force' => true, '--database' => self::CONNECTION]);
            }
            DB::connection(self::CONNECTION)->table('users')->delete();

            $this->line(__('release.sql.step_dump'));
            $this->dump($base, $name, $out);
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            config(['database.default' => $default]);
            DB::purge(self::CONNECTION);
            DB::connection($default)->statement("DROP DATABASE IF EXISTS `{$name}`");
        }

        $this->info(__('release.sql.done', ['file' => $out, 'size' => round(filesize($out) / 1048576, 1)]));

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $base */
    private function dump(array $base, string $name, string $out): void
    {
        File::ensureDirectoryExists(dirname($out));
        $program = $this->option('mysqldump') ?: (env('MYSQLDUMP') ?: 'mysqldump');
        $process = new Process([
            $program, '--host='.$base['host'], '--port='.$base['port'], '--user='.$base['username'],
            '--single-transaction', '--no-tablespaces', '--skip-comments', '--skip-add-locks', '--set-gtid-purged=OFF',
            '--default-character-set=utf8mb4', '--result-file='.$out, $name,
        ], null, ['MYSQL_PWD' => (string) $base['password']], null, 600);
        $process->run();
        if (! $process->isSuccessful()) {
            // The password never reaches the message (it went in the environment).
            throw new RuntimeException(__('release.sql.dump_failed', ['error' => trim($process->getErrorOutput())]));
        }
    }
}
