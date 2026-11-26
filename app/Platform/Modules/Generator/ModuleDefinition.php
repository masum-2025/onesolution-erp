<?php

namespace App\Platform\Modules\Generator;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A module described for the generator (make:erp-module): its key, names
 * in English and Bangla, the modules it needs, and its entities with their
 * fields, plus rules. Read from a PHP file returning an array, checked
 * strictly (every problem listed at once) and normalised:
 *
 *   field types   text, long_text, translatable, integer, quantity (stored
 *                 in thousandths, column NAME_milli), money (minor units of
 *                 the company's currency, column NAME_minor), date, boolean,
 *                 enum (options with labels), belongs_to (another entity of
 *                 the module, NAME ends in _id), employee (an HRM employee,
 *                 NAME ends in _id; needs hrm)
 *   per entity    title (a text or translatable field), search, filters
 *                 (enum or boolean fields), columns shown in the list,
 *                 unique fields
 *
 * Labels are given as ['en' => …, 'bn' => …]; both are required.
 *
 * Blueprint v2 (VB-0): the same definition may be a JSON file (what the
 * Studio and the AI will write), and each entity may switch on blocks:
 *
 *   numbering     a number per record ("SR-2026-00001"): prefix rule
 *                 KEY.ENTITY_number_prefix, a running count per year
 *   workflow      states (the first is where a record starts), transitions
 *                 (from, to, label, permission manage|approve, not_by_maker),
 *                 locked states (no change, no removal, no files)
 *   attachments   papers on a record (PDF or image) on the private disk,
 *                 opened by a short-lived signed link; size rule
 *                 KEY.file_max_kb; max_files per record
 */
final class ModuleDefinition
{
    public const TYPES = ['text', 'long_text', 'translatable', 'integer', 'quantity', 'money', 'date', 'boolean', 'enum', 'belongs_to', 'employee'];

    public const BLOCKS = ['numbering', 'workflow', 'attachments'];

    /** Columns every table has, never a field's name. */
    private const RESERVED = ['id', 'organization_id', 'unit_id', 'version', 'op_id', 'created_by', 'created_at', 'updated_at', 'currency', 'deleted_at'];

    /** Entity names the blocks' own tables use. */
    private const RESERVED_ENTITIES = ['sequence', 'attached_file'];

    /** @var list<string> */
    private array $problems = [];

    /**
     * @param  array<string, mixed>  $data
     */
    /** @var array<string, mixed> The definition as given (before defaults), kept as blueprint.json. */
    public array $source = [];

    private function __construct(public array $data) {}

    /**
     * A PHP file returning an array, or a JSON blueprint (.json).
     *
     * @param  list<string>  $icons  Menu icons the app has.
     * @param  list<string>  $existingKeys  Module keys already installed.
     */
    public static function fromFile(string $path, array $icons, array $existingKeys): self
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("No definition file at {$path}.");
        }
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'json') {
            try {
                $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new InvalidArgumentException('The blueprint is not valid JSON: '.$exception->getMessage());
            }
            if (! is_array($data)) {
                throw new InvalidArgumentException('The blueprint must be a JSON object.');
            }
        } else {
            $data = require $path;
            if (! is_array($data)) {
                throw new InvalidArgumentException('The definition file must return an array.');
            }
        }

        return self::fromArray($data, $icons, $existingKeys);
    }

    /**
     * A definition already read (a JSON blueprint decoded, or a PHP array).
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $icons
     * @param  list<string>  $existingKeys
     */
    public static function fromArray(array $data, array $icons, array $existingKeys): self
    {
        unset($data['$schema']);
        $definition = new self($data);
        $definition->source = $data;
        $definition->check($icons, $existingKeys);
        if ($definition->problems !== []) {
            throw new InvalidArgumentException("The definition has problems:\n - ".implode("\n - ", $definition->problems));
        }
        $definition->normalise();

        return $definition;
    }

    public function key(): string
    {
        return $this->data['key'];
    }

    /** "fleet_management" -> "FleetManagement" */
    public function studly(): string
    {
        return Str::studly($this->data['key']);
    }

    /** "fleet_management" -> "fleet-management" (addresses). */
    public function slug(): string
    {
        return str_replace('_', '-', $this->data['key']);
    }

    /** @return array<string, array<string, mixed>> */
    public function entities(): array
    {
        return $this->data['entities'];
    }

    /** Whether any entity switches the block on. */
    public function uses(string $block): bool
    {
        foreach ($this->data['entities'] as $entity) {
            if ($entity['blocks'][$block] !== null) {
                return true;
            }
        }

        return false;
    }

    /** Whether some transition needs the approve permission. */
    public function needsApprove(): bool
    {
        foreach ($this->data['entities'] as $entity) {
            foreach ($entity['blocks']['workflow']['transitions'] ?? [] as $transition) {
                if ($transition['permission'] === 'approve') {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param  list<string>  $icons  @param  list<string>  $existingKeys */
    private function check(array $icons, array $existingKeys): void
    {
        $d = $this->data;
        $key = $d['key'] ?? null;
        if (! is_string($key) || ! preg_match('/^[a-z][a-z0-9_]{1,30}$/', $key)) {
            $this->problems[] = 'key: lower-case letters, digits and _ (2-31), starting with a letter.';
        } elseif (in_array($key, $existingKeys, true)) {
            $this->problems[] = "key: a module \"{$key}\" already exists.";
        }
        $this->label($d['name'] ?? null, 'name');
        $this->label($d['description'] ?? null, 'description');
        foreach ((array) ($d['requires'] ?? []) as $required) {
            if (! is_string($required) || ! preg_match('/^[a-z][a-z0-9_]*$/', $required)) {
                $this->problems[] = 'requires: module keys only.';
            }
        }
        if (isset($d['icon']) && ! in_array($d['icon'], $icons, true)) {
            $this->problems[] = 'icon: one of '.implode(', ', $icons).'.';
        }
        $entities = $d['entities'] ?? null;
        if (! is_array($entities) || $entities === []) {
            $this->problems[] = 'entities: at least one.';

            return;
        }
        foreach ($entities as $name => $entity) {
            $this->entity((string) $name, (array) $entity, array_keys($entities), in_array('hrm', (array) ($d['requires'] ?? []), true));
        }
        foreach ((array) ($d['rules'] ?? []) as $index => $rule) {
            $where = "rules.{$index}";
            if (! is_string($rule['name'] ?? null) || ! preg_match('/^[a-z][a-z0-9_]*$/', $rule['name'])) {
                $this->problems[] = "{$where}.name: snake_case.";
            } elseif ($rule['name'] === 'file_max_kb' || str_ends_with($rule['name'], '_number_prefix')) {
                $this->problems[] = "{$where}.name: file_max_kb and *_number_prefix belong to the blocks.";
            }
            if (! in_array($rule['type'] ?? null, ['integer', 'boolean', 'string', 'enum'], true)) {
                $this->problems[] = "{$where}.type: integer, boolean, string or enum.";
            }
            if (($rule['type'] ?? null) === 'enum' && empty($rule['options'])) {
                $this->problems[] = "{$where}.options: an enum rule lists its options.";
            }
            if (! array_key_exists('default', $rule)) {
                $this->problems[] = "{$where}.default: required.";
            }
            $this->label($rule['label'] ?? null, "{$where}.label");
            $this->label($rule['description'] ?? null, "{$where}.description");
        }
    }

    /** @param  array<string, mixed>  $entity  @param  list<string|int>  $names */
    private function entity(string $name, array $entity, array $names, bool $hrm): void
    {
        $where = "entities.{$name}";
        if (! preg_match('/^[a-z][a-z0-9_]{1,30}$/', $name) || Str::plural($name) === $name) {
            $this->problems[] = "{$where}: a singular snake_case name (e.g. vehicle).";
        }
        if (in_array($name, self::RESERVED_ENTITIES, true)) {
            $this->problems[] = "{$where}: ".implode(' and ', self::RESERVED_ENTITIES).' are the blocks\' own tables; choose another name.';
        }
        $this->blocks($where, (array) ($entity['blocks'] ?? []), (array) ($entity['fields'] ?? []));
        $this->label($entity['label'] ?? null, "{$where}.label");
        $this->label($entity['plural'] ?? null, "{$where}.plural");
        $fields = $entity['fields'] ?? null;
        if (! is_array($fields) || $fields === []) {
            $this->problems[] = "{$where}.fields: at least one.";

            return;
        }
        $lower = [];
        foreach ($fields as $field => $spec) {
            $at = "{$where}.fields.{$field}";
            if (! preg_match('/^[a-z][a-z0-9_]{0,40}$/', (string) $field) || in_array($field, self::RESERVED, true)) {
                $this->problems[] = "{$at}: snake_case, not one of ".implode(', ', self::RESERVED).'.';
            }
            if (isset($lower[strtolower((string) $field)])) {
                $this->problems[] = "{$at}: two fields with the same name.";
            }
            $lower[strtolower((string) $field)] = true;
            $type = $spec['type'] ?? null;
            if (! in_array($type, self::TYPES, true)) {
                $this->problems[] = "{$at}.type: one of ".implode(', ', self::TYPES).'.';

                continue;
            }
            $this->label($spec['label'] ?? null, "{$at}.label");
            if ($type === 'enum') {
                if (empty($spec['options']) || ! is_array($spec['options'])) {
                    $this->problems[] = "{$at}.options: value => ['en' => …, 'bn' => …].";
                } else {
                    foreach ($spec['options'] as $value => $label) {
                        if (! preg_match('/^[a-z0-9_]{1,30}$/', (string) $value)) {
                            $this->problems[] = "{$at}.options.{$value}: snake_case values.";
                        }
                        $this->label($label, "{$at}.options.{$value}");
                    }
                }
            }
            if (in_array($type, ['belongs_to', 'employee'], true) && ! str_ends_with((string) $field, '_id')) {
                $this->problems[] = "{$at}: the name of a {$type} field ends in _id.";
            }
            if ($type === 'belongs_to' && (! in_array($spec['entity'] ?? null, $names, true) || ($spec['entity'] ?? null) === $name)) {
                $this->problems[] = "{$at}.entity: another entity of this module.";
            }
            if ($type === 'employee' && ! $hrm) {
                $this->problems[] = "{$at}: employee fields need 'hrm' in requires.";
            }
            if (! empty($spec['unique']) && ! in_array($type, ['text', 'integer'], true)) {
                $this->problems[] = "{$at}.unique: only text and integer fields.";
            }
            if (isset($spec['max']) && (! is_int($spec['max']) || $spec['max'] < 1 || $spec['max'] > 255)) {
                $this->problems[] = "{$at}.max: 1-255.";
            }
        }
        $title = $entity['title'] ?? array_key_first($fields);
        if (! in_array($fields[$title]['type'] ?? null, ['text', 'translatable'], true)) {
            $this->problems[] = "{$where}.title: a text or translatable field.";
        }
        foreach ((array) ($entity['filters'] ?? []) as $filter) {
            if (! in_array($fields[$filter]['type'] ?? null, ['enum', 'boolean', 'belongs_to', 'employee'], true)) {
                $this->problems[] = "{$where}.filters.{$filter}: an enum, boolean or link field.";
            }
        }
        foreach ([...(array) ($entity['search'] ?? []), ...(array) ($entity['columns'] ?? [])] as $column) {
            if (! isset($fields[$column])) {
                $this->problems[] = "{$where}: \"{$column}\" is not a field.";
            }
        }
        foreach ((array) ($entity['search'] ?? []) as $column) {
            if (! in_array($fields[$column]['type'] ?? null, ['text', 'long_text'], true)) {
                $this->problems[] = "{$where}.search.{$column}: text fields only.";
            }
        }
    }

    /**
     * An entity's blocks: each true (defaults), an object of options, or false/absent (off).
     *
     * @param  array<string, mixed>  $blocks  @param  array<string, mixed>  $fields
     */
    private function blocks(string $where, array $blocks, array $fields): void
    {
        foreach (array_keys($blocks) as $block) {
            if (! in_array($block, self::BLOCKS, true)) {
                $this->problems[] = "{$where}.blocks.{$block}: one of ".implode(', ', self::BLOCKS).'.';
            }
        }
        foreach ($blocks as $block => $options) {
            if ($options !== true && $options !== false && $options !== null && ! is_array($options)) {
                $this->problems[] = "{$where}.blocks.{$block}: true, false or an object of options.";
            }
        }
        $on = fn (string $block) => isset($blocks[$block]) && $blocks[$block] !== false;
        $options = fn (string $block) => is_array($blocks[$block] ?? null) ? $blocks[$block] : [];

        if ($on('numbering')) {
            $at = "{$where}.blocks.numbering";
            $prefix = $options('numbering')['prefix'] ?? null;
            if ($prefix !== null && (! is_string($prefix) || ! preg_match('/^[A-Za-z0-9]{1,8}$/', $prefix))) {
                $this->problems[] = "{$at}.prefix: 1-8 letters or digits.";
            }
            if (isset($fields['number'])) {
                $this->problems[] = "{$at}: the block adds the field \"number\"; remove yours.";
            }
        }

        if ($on('workflow')) {
            $at = "{$where}.blocks.workflow";
            $workflow = $options('workflow');
            $states = $workflow['states'] ?? null;
            if (isset($fields['status'])) {
                $this->problems[] = "{$at}: the block adds the field \"status\"; remove yours.";
            }
            if (! is_array($states) || count($states) < 2) {
                $this->problems[] = "{$at}.states: at least two, state => ['en' => …, 'bn' => …] (the first is where a record starts).";
                $states = [];
            }
            foreach ($states as $state => $label) {
                if (! preg_match('/^[a-z][a-z0-9_]{0,29}$/', (string) $state)) {
                    $this->problems[] = "{$at}.states.{$state}: snake_case.";
                }
                $this->label($label, "{$at}.states.{$state}");
            }
            $transitions = $workflow['transitions'] ?? null;
            if (! is_array($transitions) || $transitions === []) {
                $this->problems[] = "{$at}.transitions: at least one, name => {from, to, label}.";
                $transitions = [];
            }
            foreach ($transitions as $name => $transition) {
                $here = "{$at}.transitions.{$name}";
                if (! preg_match('/^[a-z][a-z0-9_]{0,29}$/', (string) $name) || $name === 'files') {
                    $this->problems[] = "{$here}: snake_case, not \"files\".";
                }
                if (! is_array($transition)) {
                    $this->problems[] = "{$here}: {from, to, label}.";

                    continue;
                }
                $from = (array) ($transition['from'] ?? []);
                $to = $transition['to'] ?? null;
                if ($from === [] || array_diff($from, array_keys($states)) !== []) {
                    $this->problems[] = "{$here}.from: one or more of the states.";
                }
                if (! is_string($to) || ! array_key_exists($to, $states)) {
                    $this->problems[] = "{$here}.to: one of the states.";
                } elseif (in_array($to, $from, true)) {
                    $this->problems[] = "{$here}.to: a state other than where it starts.";
                }
                if (! in_array($transition['permission'] ?? 'manage', ['manage', 'approve'], true)) {
                    $this->problems[] = "{$here}.permission: manage or approve.";
                }
                if (isset($transition['not_by_maker']) && ! is_bool($transition['not_by_maker'])) {
                    $this->problems[] = "{$here}.not_by_maker: true or false.";
                }
                $this->label($transition['label'] ?? null, "{$here}.label");
            }
            foreach ((array) ($workflow['locked'] ?? []) as $state) {
                if (! array_key_exists((string) $state, $states)) {
                    $this->problems[] = "{$at}.locked.{$state}: one of the states.";
                } elseif ((string) $state === (string) array_key_first($states)) {
                    $this->problems[] = "{$at}.locked.{$state}: not the first state (a new record would be locked at once).";
                }
            }
        }

        if ($on('attachments')) {
            $max = $options('attachments')['max_files'] ?? 10;
            if (! is_int($max) || $max < 1 || $max > 50) {
                $this->problems[] = "{$where}.blocks.attachments.max_files: 1-50.";
            }
        }
    }

    private function label(mixed $label, string $where): void
    {
        if (! is_array($label) || ! is_string($label['en'] ?? null) || trim($label['en']) === '' || ! is_string($label['bn'] ?? null) || trim($label['bn']) === '') {
            $this->problems[] = "{$where}: ['en' => …, 'bn' => …], both written.";
        }
    }

    /** Defaults filled in; each field gains its API/column name. */
    private function normalise(): void
    {
        $this->data['requires'] = array_values((array) ($this->data['requires'] ?? []));
        $this->data['sectors'] = $this->data['sectors'] ?? ['*'];
        $this->data['plans'] = $this->data['plans'] ?? ['*'];
        $this->data['icon'] = $this->data['icon'] ?? 'package';
        $this->data['rules'] = array_values((array) ($this->data['rules'] ?? []));
        foreach ($this->data['entities'] as $name => &$entity) {
            $entity['name'] = $name;
            $entity['plural_name'] = Str::plural($name);
            $entity['class'] = Str::studly($name);
            $entity['plural_class'] = Str::studly($entity['plural_name']);
            $entity['table'] = $this->data['key'].'_'.$entity['plural_name'];
            $entity['title'] = $entity['title'] ?? array_key_first($entity['fields']);
            $entity['search'] = array_values((array) ($entity['search'] ?? []));
            $entity['filters'] = array_values((array) ($entity['filters'] ?? []));
            $entity['columns'] = array_values((array) ($entity['columns'] ?? array_slice(array_keys($entity['fields']), 0, 4)));
            $blocks = (array) ($entity['blocks'] ?? []);
            $options = fn (string $block) => ($blocks[$block] ?? false) === false || ($blocks[$block] ?? null) === null ? null : (is_array($blocks[$block]) ? $blocks[$block] : []);
            $numbering = $options('numbering');
            $workflow = $options('workflow');
            $attachments = $options('attachments');
            $entity['blocks'] = [
                'numbering' => $numbering === null ? null : [
                    'prefix' => strtoupper($numbering['prefix'] ?? substr(str_replace('_', '', $name), 0, 3)),
                    'rule' => "{$name}_number_prefix",
                ],
                'workflow' => $workflow === null ? null : [
                    'states' => $workflow['states'],
                    'start' => (string) array_key_first($workflow['states']),
                    'locked' => array_values(array_map('strval', (array) ($workflow['locked'] ?? []))),
                    'transitions' => array_map(fn (array $transition) => [
                        'from' => array_values((array) $transition['from']), 'to' => $transition['to'], 'label' => $transition['label'],
                        'permission' => $transition['permission'] ?? 'manage', 'not_by_maker' => (bool) ($transition['not_by_maker'] ?? false),
                    ], $workflow['transitions']),
                ],
                'attachments' => $attachments === null ? null : ['max_files' => (int) ($attachments['max_files'] ?? 10)],
            ];
            foreach ($entity['fields'] as $field => &$spec) {
                $spec['name'] = $field;
                $spec['column'] = match ($spec['type']) {
                    'quantity' => "{$field}_milli",
                    'money' => "{$field}_minor",
                    default => $field,
                };
                $spec['required'] = (bool) ($spec['required'] ?? false);
                $spec['unique'] = (bool) ($spec['unique'] ?? false);
                $spec['max'] = $spec['max'] ?? ($spec['type'] === 'text' ? 150 : null);
            }
            unset($spec);
        }
        unset($entity);
    }
}
