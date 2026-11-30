<?php

namespace App\Platform\Modules\Generator;

use Carbon\CarbonImmutable;
use Closure;
use InvalidArgumentException;

/**
 * Writes a generated module under a root folder (the app's base path, or a
 * test folder) with the generation gap (GenerationGap):
 *
 * - create: everything, plus blueprint.json (yours to edit), the lock (the
 *   blueprint as last generated) and the checksums of the generator's files.
 * - update: rewrites only the generator's files, writes the developer's
 *   files that do not exist yet (a new entity's classes) and a migration
 *   that only adds. Stops when a generator file was changed by hand (unless
 *   forced), and when the blueprint takes something away that holds data
 *   (an entity, a block, a field's type): nothing is ever dropped.
 */
final class ModuleFiles
{
    /**
     * @param  list<string>  $icons  Menu icons the app has (to read the lock back).
     * @param  Closure(list<string>): void|null  $format  Formats the written files (Pint) before they are summed.
     */
    public function __construct(private string $root, private array $icons, private ?Closure $format = null, private ?ModuleChecker $checker = null) {}

    /**
     * Every path that exists already (letter case ignored).
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    public function clashes(array $paths): array
    {
        return array_values(array_filter($paths, fn (string $path) => $this->existsAnyCase($this->full($path))));
    }

    /**
     * The files a first make writes (generator's and developer's).
     *
     * @return array{generated: array<string, string>, owned: array<string, string>}
     */
    public function plan(ModuleDefinition $definition, ?CarbonImmutable $now = null): array
    {
        // VB-5d-3: automations run in no-code apps only; written code would silently lose them.
        $automated = array_keys(array_filter($definition->entities(), fn (array $entity) => ($entity['automations'] ?? []) !== []));
        if ($automated !== []) {
            throw new InvalidArgumentException("Nothing was written:\n - ".implode("\n - ", array_map(
                fn (string $name) => "entities.{$name}.automations: automations run only in no-code apps (publish from the Studio); code generation does not write them yet.",
                $automated,
            )));
        }
        $plan = (new GenerationGap($definition->studly()))->split((new ModuleWriter($definition, $now))->files());
        // The generator's own output keeps the platform's rules (ModuleChecker), or nothing is written.
        $problems = $this->checker?->check($definition->key(), $plan['owned'] + $plan['generated']) ?? [];
        if ($problems !== []) {
            throw new InvalidArgumentException("Nothing was written; the generated code breaks the platform's rules:\n".ModuleChecker::describe($problems));
        }

        return $plan;
    }

    /** @param  array{generated: array<string, string>, owned: array<string, string>}  $plan */
    public function create(ModuleDefinition $definition, array $plan): void
    {
        $all = $plan['owned'] + $plan['generated'];
        foreach ($all as $path => $contents) {
            $this->put($path, $contents);
        }
        $this->finish($definition, array_keys($all), array_keys($plan['generated']));
    }

    /**
     * Brings a module made with the gap in line with a changed blueprint.
     *
     * @return array{written: list<string>, added: list<string>, removed: list<string>, migration: ?string, warnings: list<string>}
     */
    public function update(ModuleDefinition $definition, bool $force, bool $dryRun, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $module = "Modules/{$definition->studly()}";
        $lock = $this->full("{$module}/".GenerationGap::LOCK);
        if (! is_file($lock)) {
            throw new InvalidArgumentException("{$module} was not made with --update support (no ".GenerationGap::LOCK.'). Read an older module\'s blueprint with module:blueprint; it is not rewritten.');
        }
        $old = ModuleDefinition::fromArray(json_decode((string) file_get_contents($lock), true) ?: [], $this->icons, []);
        if ($old->key() !== $definition->key()) {
            throw new InvalidArgumentException("The blueprint is for \"{$definition->key()}\", the module is \"{$old->key()}\".");
        }
        [$added, $problems, $warnings] = $this->changes($old, $definition);

        $sums = json_decode((string) @file_get_contents($this->full("{$module}/".GenerationGap::SUMS)), true) ?: [];
        $changed = [];
        foreach ($sums as $path => $sum) {
            if (is_file($this->full($path)) && hash_file('sha256', $this->full($path)) !== $sum) {
                $changed[] = $path;
            }
        }
        if ($changed !== [] && ! $force) {
            $problems[] = "These generated files were changed by hand (move the change into the class without \"Base\", or run with --force to lose it):\n   ".implode("\n   ", $changed);
        }
        if ($problems !== []) {
            throw new InvalidArgumentException("Nothing was written:\n - ".implode("\n - ", $problems));
        }

        $plan = $this->plan($definition, $now);
        $migrations = "{$module}/database/migrations/";
        $newOwned = array_filter($plan['owned'], fn (string $path) => ! str_starts_with($path, $migrations) && ! $this->existsAnyCase($this->full($path)), ARRAY_FILTER_USE_KEY);
        $migration = (new ModuleWriter($definition, $now))->addMigration($added);
        if ($migration !== null) {
            $newOwned["{$migrations}tenant/{$now->format('Y_m_d_His')}_update_{$definition->key()}_tables.php"] = $migration;
        }
        $removed = array_values(array_diff(array_keys($sums), array_keys($plan['generated'])));
        $result = [
            'written' => array_keys($plan['generated']),
            'added' => array_keys($newOwned),
            'removed' => $removed,
            'migration' => $migration === null ? null : array_key_last($newOwned),
            'warnings' => $warnings,
        ];
        if ($dryRun) {
            return $result;
        }

        foreach ($plan['generated'] + $newOwned as $path => $contents) {
            $this->put($path, $contents);
        }
        foreach ($removed as $path) {
            @unlink($this->full($path));
        }
        $this->finish($definition, [...array_keys($plan['generated']), ...array_keys($newOwned)], array_keys($plan['generated']));

        return $result;
    }

    /**
     * A module's blueprint read back: its blueprint.json (with the generated
     * files changed by hand, and whether it holds changes not generated yet),
     * or, for a module made before blueprints, its definition file in
     * database/module-definitions turned into the same blueprint.
     *
     * @return array{blueprint: array<string, mixed>, from: string, changed: list<string>, pending: bool, gap: bool}
     */
    public function blueprintOf(string $module): array
    {
        $studly = str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $module)));
        $dir = "Modules/{$studly}";
        if (! is_dir($this->full($dir))) {
            throw new InvalidArgumentException("No module {$dir}.");
        }
        $own = "{$dir}/blueprint.json";
        if (is_file($this->full($own))) {
            $source = json_decode((string) file_get_contents($this->full($own)), true);
            if (! is_array($source)) {
                throw new InvalidArgumentException("{$own} is not valid JSON.");
            }
            ModuleDefinition::fromArray($source, $this->icons, []);
            $sums = json_decode((string) @file_get_contents($this->full("{$dir}/".GenerationGap::SUMS)), true) ?: [];
            $changed = array_keys(array_filter($sums, fn (string $sum, string $path) => is_file($this->full($path)) && hash_file('sha256', $this->full($path)) !== $sum, ARRAY_FILTER_USE_BOTH));
            $lock = json_decode((string) @file_get_contents($this->full("{$dir}/".GenerationGap::LOCK)), true);

            return ['blueprint' => $source, 'from' => $own, 'changed' => $changed, 'pending' => $lock !== $source, 'gap' => is_array($lock)];
        }
        $manifest = $this->full("{$dir}/manifest.php");
        $key = is_file($manifest) ? ((require $manifest)['key'] ?? null) : null;
        foreach (glob($this->full('database/module-definitions/*.php')) ?: [] as $file) {
            $data = require $file;
            if (is_array($data) && ($data['key'] ?? null) === $key) {
                ModuleDefinition::fromArray($data, $this->icons, []);
                $from = 'database/module-definitions/'.basename($file);

                return ['blueprint' => ['$schema' => 'blueprint-v2', ...$data], 'from' => $from, 'changed' => [], 'pending' => false, 'gap' => false];
            }
        }

        throw new InvalidArgumentException("{$dir} has no blueprint.json and no definition in database/module-definitions: it was not made by make:erp-module.");
    }

    /**
     * What the new blueprint adds to the old one, what it may not take away,
     * and what stays in the database although the blueprint dropped it.
     *
     * @return array{0: array<string, mixed>, 1: list<string>, 2: list<string>}
     */
    private function changes(ModuleDefinition $old, ModuleDefinition $new): array
    {
        $added = ['entities' => [], 'fields' => [], 'numbering' => [], 'workflow' => [], 'approval' => [], 'ledger_posting' => [], 'reversal' => [], 'currency' => [], 'indexes' => [],
            'sequences' => $new->uses('numbering') && ! $old->uses('numbering'),
            'attached_files' => $new->uses('attachments') && ! $old->uses('attachments'),
            'decisions' => $new->uses('approval') && ! $old->uses('approval')];
        $problems = [];
        $warnings = [];
        $newEntities = $new->entities();
        foreach ($old->entities() as $name => $was) {
            if (! isset($newEntities[$name])) {
                $problems[] = "entities.{$name}: an entity cannot be taken away by --update (its table holds records); remove it by hand.";

                continue;
            }
            $is = $newEntities[$name];
            // Portal: people's links name the record kind; posting: journals name the records.
            foreach (['numbering', 'workflow', 'attachments', 'approval', 'portal', 'ledger_posting'] as $block) {
                if ($was['blocks'][$block] !== null && $is['blocks'][$block] === null) {
                    $problems[] = "entities.{$name}.blocks.{$block}: a block cannot be switched off by --update (its data stays); remove it by hand.";
                } elseif ($was['blocks'][$block] === null && $is['blocks'][$block] !== null && ! in_array($block, ['attachments', 'portal'], true)) {
                    $added[$block][] = $name;
                }
            }
            $wasLedger = $was['blocks']['ledger_posting'];
            $isLedger = $is['blocks']['ledger_posting'];
            if ($wasLedger !== null && $isLedger !== null) {
                if ($wasLedger['reverse_on'] === null && $isLedger['reverse_on'] !== null) {
                    $added['reversal'][] = $name;
                } elseif ($wasLedger['reverse_on'] !== null && $isLedger['reverse_on'] === null) {
                    $problems[] = "entities.{$name}.blocks.ledger_posting.reverse_on: cannot be taken away by --update (posted-back journals name it); remove it by hand.";
                }
                if ($wasLedger['debit']['key'] !== $isLedger['debit']['key'] || $wasLedger['credit']['key'] !== $isLedger['credit']['key']) {
                    $warnings[] = "entities.{$name}.blocks.ledger_posting: a posting key changed; companies map the new key to an account before the next posting.";
                }
            }
            if (($was['blocks']['workflow'] ?? null) !== null && ($is['blocks']['workflow'] ?? null) !== null
                && array_diff(array_keys($was['blocks']['workflow']['states']), array_keys($is['blocks']['workflow']['states'])) !== []) {
                $warnings[] = "entities.{$name}.blocks.workflow: a state was taken away; records still in it keep it.";
            }
            foreach ($was['fields'] as $field => $spec) {
                $now = $is['fields'][$field] ?? null;
                if ($now === null) {
                    $warnings[] = "entities.{$name}.fields.{$field}: no longer in the blueprint; the column {$spec['column']} stays in the table.";
                } elseif ($now['type'] !== $spec['type']) {
                    $problems[] = "entities.{$name}.fields.{$field}: the type cannot change ({$spec['type']} to {$now['type']}); add a new field instead.";
                } elseif ($spec['type'] === 'text' && $now['max'] > $spec['max']) {
                    $problems[] = "entities.{$name}.fields.{$field}: max cannot grow ({$spec['max']} to {$now['max']}) by --update; change the column by hand.";
                } elseif ($now['unique'] && ! $spec['unique']) {
                    $added['indexes'][$name][] = $field;
                } elseif (! $now['unique'] && $spec['unique']) {
                    $warnings[] = "entities.{$name}.fields.{$field}: no longer unique; the unique index stays until removed by hand.";
                }
            }
            foreach (array_diff_key($is['fields'], $was['fields']) as $field => $spec) {
                $added['fields'][$name][] = $field;
            }
            $money = fn (array $entity) => array_filter($entity['fields'], fn (array $field) => $field['type'] === 'money') !== [];
            if ($money($is) && ! $money($was)) {
                $added['currency'][] = $name;
            }
        }
        $added['entities'] = array_keys(array_diff_key($newEntities, $old->entities()));

        return [$added, $problems, $warnings];
    }

    /**
     * Formats what was written, then keeps the blueprint, the lock and the
     * checksums of the generator's files (as they are on disk, formatted).
     *
     * @param  list<string>  $written
     * @param  list<string>  $generated
     */
    private function finish(ModuleDefinition $definition, array $written, array $generated): void
    {
        if ($this->format !== null) {
            ($this->format)($written);
        }
        $module = "Modules/{$definition->studly()}";
        $json = json_encode(['$schema' => 'blueprint-v2', ...$definition->source], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        $this->put("{$module}/blueprint.json", $json);
        $this->put("{$module}/".GenerationGap::LOCK, $json);
        $sums = [];
        foreach ($generated as $path) {
            $sums[$path] = hash_file('sha256', $this->full($path));
        }
        ksort($sums);
        $this->put("{$module}/".GenerationGap::SUMS, json_encode($sums, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    private function put(string $path, string $contents): void
    {
        $full = $this->full($path);
        if (! is_dir(dirname($full))) {
            mkdir(dirname($full), 0775, true);
        }
        file_put_contents($full, $contents);
    }

    private function full(string $path): string
    {
        return rtrim($this->root, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    /** Whether a path exists, letter case ignored (Windows treats Foo.php and foo.php as one file). */
    public function existsAnyCase(string $path): bool
    {
        if (file_exists($path)) {
            return true;
        }
        $parent = dirname($path);
        while (! is_dir($parent) && $parent !== dirname($parent)) {
            $parent = dirname($parent);
        }
        $relative = substr($path, strlen($parent) + 1);
        $current = $parent;
        foreach (explode(DIRECTORY_SEPARATOR, str_replace('/', DIRECTORY_SEPARATOR, $relative)) as $part) {
            $match = null;
            foreach (is_dir($current) ? (scandir($current) ?: []) : [] as $entry) {
                if (strcasecmp($entry, $part) === 0) {
                    $match = $entry;
                    break;
                }
            }
            if ($match === null) {
                return false;
            }
            $current .= DIRECTORY_SEPARATOR.$match;
        }

        return true;
    }
}
