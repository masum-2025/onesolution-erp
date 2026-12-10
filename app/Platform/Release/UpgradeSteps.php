<?php

namespace App\Platform\Release;

use App\Platform\Demo\Models\Demo;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * The commands an upgrade runs after new code is in place, in order — the same
 * list as a manual deploy (docs/ops/server-setup.md B6). A command a disabled or
 * missing module would add is skipped.
 */
class UpgradeSteps
{
    /**
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    public function steps(): array
    {
        return [
            ['migrate', ['--force' => true]],
            ['tenants:migrate', []],
            ['rules:sync', []],
            ['access:sync', []],
            ['accounting:map-postings', []],
            ['addons:sync-prices', []],
            ['optimize:clear', []],
            ['queue:restart', []],
        ];
    }

    /**
     * Commands run once the site is back online: a failure warns, it never keeps the site down.
     * The live demos get what the new release adds to them (demo:prepare adds only what is
     * missing and changes nothing else), on a copy that has demos; one without stays without.
     *
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    public function afterOnline(): array
    {
        return Schema::hasTable((new Demo)->getTable()) && Demo::query()->exists() ? [['demo:prepare', []]] : [];
    }

    public function has(string $command): bool
    {
        return array_key_exists($command, Artisan::all());
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function run(string $command, array $parameters): int
    {
        return Artisan::call($command, $parameters);
    }

    public function output(): string
    {
        return Artisan::output();
    }

    public function backup(): int
    {
        return Artisan::call('backup:run', ['--no-prune' => true]);
    }

    public function down(): void
    {
        Artisan::call('down', ['--retry' => 60]);
    }

    public function up(): void
    {
        Artisan::call('up');
    }
}
