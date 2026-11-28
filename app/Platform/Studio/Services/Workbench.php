<?php

namespace App\Platform\Studio\Services;

use App\Models\User;
use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Studio\Exceptions\StudioException;
use App\Platform\Studio\Models\StudioBlueprint;
use InvalidArgumentException;

/**
 * What the Studio does with a blueprint (VB-3a): lists its problems (each
 * with its place, for the editor), says what the module will have
 * (permissions, menu, rules, events, portal kinds, posting keys), the files
 * it would write, where it sits among the other modules, and makes the code
 * (developer machines only). A module whose folder is in the code already is
 * updated (only the generator's files), never made again.
 */
class Workbench
{
    public function __construct(private ModuleGenerator $generator, private ModuleRegistry $registry, private Blueprints $blueprints) {}

    /** Code is made only on a developer machine (never in production). */
    public static function canGenerate(): bool
    {
        return ! app()->environment('production');
    }

    /** "create" for a new module, "update" for one made from a blueprint that is in the code. */
    public function mode(StudioBlueprint $draft): string
    {
        return $this->generator->updatable($draft->key) ? 'update' : 'create';
    }

    /**
     * @return list<array{path: ?string, message: string}>
     */
    public function problems(StudioBlueprint $draft): array
    {
        return array_map(function (string $problem) {
            // "entities.x.fields.y: message"; a problem with no place has none.
            if (preg_match('/^([A-Za-z0-9_.$*-]+):\s(.+)$/s', $problem, $match)) {
                return ['path' => $match[1], 'message' => $match[2]];
            }

            return ['path' => null, 'message' => $problem];
        }, $this->generator->problems($draft->blueprint, $this->mode($draft) === 'update'));
    }

    /**
     * What the module will have, as its manifest will say.
     *
     * @return array{permissions: list<string>, menu: list<array{key: string, label: array, route: string}>, rules: list<array{key: string, type: string, from: string}>, events: list<string>, portal_kinds: list<string>, posting_keys: list<array{key: string, type: string}>}|null
     */
    public function summary(StudioBlueprint $draft): ?array
    {
        $definition = $this->definition($draft);
        if ($definition === null) {
            return null;
        }
        $key = $definition->key();
        $slug = $definition->slug();
        $rules = array_map(fn (array $rule) => ['key' => "{$key}.{$rule['name']}", 'type' => $rule['type'], 'from' => 'blueprint'], $definition->data['rules']);
        $menu = $events = $portal = $posting = [];
        foreach ($definition->entities() as $entity) {
            $menu[] = ['key' => $entity['plural_name'], 'label' => $entity['plural'] ?? $entity['label'], 'route' => "/{$slug}/".str_replace('_', '-', $entity['plural_name'])];
            if (($numbering = $entity['blocks']['numbering']) !== null) {
                $rules[] = ['key' => "{$key}.{$numbering['rule']}", 'type' => 'string', 'from' => 'numbering'];
            }
            if ($entity['blocks']['portal'] !== null) {
                $portal[] = $entity['blocks']['portal']['key'];
            }
            if (($ledger = $entity['blocks']['ledger_posting']) !== null) {
                foreach (['debit', 'credit'] as $side) {
                    $posting[$ledger[$side]['key']] = ['key' => $ledger[$side]['key'], 'type' => $ledger[$side]['type']];
                }
                $events[] = "{$key}.{$entity['name']}.posted";
            }
        }
        foreach ($definition->entities() as $entity) {
            if (($approval = $entity['blocks']['approval']) !== null && $approval['rule'] !== null) {
                $rules[] = ['key' => "{$key}.{$approval['rule']}", 'type' => 'money', 'from' => 'approval'];
            }
        }
        if ($definition->uses('attachments')) {
            $rules[] = ['key' => "{$key}.file_max_kb", 'type' => 'integer', 'from' => 'attachments'];
        }

        return [
            'permissions' => ["{$key}.view", "{$key}.manage", ...($definition->needsApprove() ? ["{$key}.approve"] : [])],
            'menu' => $menu,
            'rules' => $rules,
            'events' => $events,
            'portal_kinds' => $portal,
            'posting_keys' => array_values($posting),
        ];
    }

    /**
     * The files code generation would write (a first make), or rewrite and
     * add (an update); null with the problems when it would refuse.
     *
     * @return array{mode: string, generated: list<string>, owned: list<string>, clashes: list<string>, removed: list<string>, migration: ?string, warnings: list<string>}|array{mode: string, problems: list<array{path: ?string, message: string}>}
     */
    public function plan(StudioBlueprint $draft): array
    {
        $mode = $this->mode($draft);
        $problems = $this->problems($draft);
        if ($problems !== []) {
            return ['mode' => $mode, 'problems' => $problems];
        }
        $definition = $this->generator->definition($draft->blueprint, $mode === 'update');
        try {
            if ($mode === 'update') {
                $result = $this->generator->update($definition, false, true);

                return ['mode' => $mode, 'generated' => $result['written'], 'owned' => $result['added'], 'clashes' => [], 'removed' => $result['removed'], 'migration' => $result['migration'], 'warnings' => $result['warnings']];
            }
            $plan = $this->generator->plan($definition);

            return ['mode' => $mode, ...$plan, 'removed' => [], 'migration' => null, 'warnings' => []];
        } catch (InvalidArgumentException $exception) {
            return ['mode' => $mode, 'problems' => self::lines($exception)];
        }
    }

    /**
     * Where the module sits: the modules it needs (and theirs), the modules
     * that need it, each with the events it sends.
     *
     * @return array{nodes: list<array{key: string, name: string, events: list<string>, is_this: bool, missing: bool}>, edges: list<array{from: string, to: string}>}
     */
    public function map(StudioBlueprint $draft): array
    {
        $key = $draft->key;
        $requires = array_values(array_filter((array) ($draft->blueprint['requires'] ?? []), 'is_string'));
        $nodes = [$key => ['key' => $key, 'name' => $draft->name, 'events' => $this->summary($draft)['events'] ?? [], 'is_this' => true, 'missing' => false]];
        $edges = [];
        $queue = array_map(fn (string $to) => [$key, $to], $requires);
        while ($queue !== []) {
            [$from, $to] = array_shift($queue);
            $edges["{$from}>{$to}"] = ['from' => $from, 'to' => $to];
            if (isset($nodes[$to])) {
                continue;
            }
            if (! $this->registry->has($to)) {
                $nodes[$to] = ['key' => $to, 'name' => ['en' => $to, 'bn' => $to], 'events' => [], 'is_this' => false, 'missing' => true];

                continue;
            }
            $nodes[$to] = $this->node($to);
            foreach ($this->registry->get($to)->requires as $next) {
                $queue[] = [$to, $next];
            }
        }
        if ($this->registry->has($key)) {
            foreach ($this->registry->dependentsOf($key) as $dependent) {
                $nodes[$dependent] ??= $this->node($dependent);
                if (in_array($key, $this->registry->get($dependent)->requires, true)) {
                    $edges["{$dependent}>{$key}"] = ['from' => $dependent, 'to' => $key];
                }
            }
        }

        return ['nodes' => array_values($nodes), 'edges' => array_values($edges)];
    }

    /**
     * Makes the code: every file or none. Problems (the blueprint's, the
     * checker's on the output, a clash, a file changed by hand) write nothing.
     *
     * @return array{mode: string, written: list<string>, added: list<string>, removed: list<string>, migration: ?string, warnings: list<string>, next: list<string>}
     */
    public function generate(StudioBlueprint $draft, User $actor): array
    {
        if (! self::canGenerate()) {
            throw StudioException::generateOff();
        }
        $mode = $this->mode($draft);
        $problems = $this->problems($draft);
        if ($problems !== []) {
            throw StudioException::hasProblems($problems);
        }
        $definition = $this->generator->definition($draft->blueprint, $mode === 'update');
        try {
            if ($mode === 'update') {
                $result = $this->generator->update($definition, false, false);
                $written = [...$result['written'], ...$result['added']];
                $out = ['mode' => $mode, 'written' => $result['written'], 'added' => $result['added'], 'removed' => $result['removed'], 'migration' => $result['migration'], 'warnings' => $result['warnings'],
                    'next' => ['composer dump-autoload', ...($result['migration'] === null ? [] : ['php artisan migrate']), "php artisan test tests/Feature/{$definition->studly()}", 'npm run build']];
            } else {
                $result = $this->generator->create($definition);
                $written = $result['written'];
                $out = ['mode' => $mode, 'written' => $result['written'], 'added' => [], 'removed' => [], 'migration' => null, 'warnings' => $result['warnings'], 'next' => ModuleGenerator::nextSteps($definition)];
            }
        } catch (InvalidArgumentException $exception) {
            throw StudioException::hasProblems(self::lines($exception));
        }
        $this->blueprints->generated($draft, $actor, $mode, $written);

        return $out;
    }

    private function definition(StudioBlueprint $draft): ?ModuleDefinition
    {
        try {
            return $this->generator->definition($draft->blueprint, $this->mode($draft) === 'update');
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** @return array{key: string, name: array{en: string, bn: string}, events: list<string>, is_this: bool, missing: bool} */
    private function node(string $key): array
    {
        $module = $this->registry->get($key);

        return ['key' => $key, 'name' => ['en' => $module->label('en'), 'bn' => $module->label('bn')], 'events' => array_values($module->events), 'is_this' => false, 'missing' => false];
    }

    /**
     * The generator's refusal, one problem per line, with no place.
     *
     * @return list<array{path: null, message: string}>
     */
    private static function lines(InvalidArgumentException $exception): array
    {
        $lines = array_values(array_filter(array_map(fn (string $line) => trim(ltrim(trim($line), '- ')), explode("\n", $exception->getMessage()))));

        return array_map(fn (string $line) => ['path' => null, 'message' => $line], $lines);
    }
}
