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
 *   approval      maker-checker on workflow steps (VB-1b): the approve and
 *                 reject steps need the approve permission and someone other
 *                 than the maker and the one who sent it; reject needs a note;
 *                 every decision is kept (append-only); with an amount (a
 *                 money field) a record at or under the money rule
 *                 KEY.ENTITY_approval_above (empty = always waits; another
 *                 currency waits) is approved on sending
 *   portal        the entity is a portal record kind KEY.ENTITY (VB-1b):
 *                 a PortalSubjectProvider that finds records of the unit and
 *                 below only, in the listed states, and shows only the
 *                 listed fields (relations, details, states); "children"
 *                 lists entities linking to it (belongs_to) whose records
 *                 the person sees on a portal page (VB-2b)
 *   ledger_posting  needs "accounting" in requires: when a record reaches
 *                 the state the step "on" leads to, its money field is posted
 *                 through Accounting's Ledger (debit/credit posting keys the
 *                 module declares, op id per record, journal_id kept); the
 *                 state "reverse_on" leads to posts it back once
 *
 * Next to the blocks, an entity may list automations (VB-5d-3, run by
 * no-code apps only): see AutomationCheck.
 */
final class ModuleDefinition
{
    public const TYPES = ['text', 'long_text', 'translatable', 'integer', 'quantity', 'money', 'date', 'boolean', 'enum', 'belongs_to', 'employee'];

    public const BLOCKS = ['numbering', 'workflow', 'attachments', 'approval', 'portal', 'ledger_posting'];

    /** Kinds of account a posting key may need (Accounting's account types). */
    public const ACCOUNT_TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];

    /** Columns every table has, never a field's name. */
    public const RESERVED = ['id', 'organization_id', 'unit_id', 'version', 'op_id', 'created_by', 'submitted_by', 'journal_id', 'reversal_journal_id', 'created_at', 'updated_at', 'currency', 'deleted_at'];

    /** Entity names the blocks' own tables use. */
    private const RESERVED_ENTITIES = ['sequence', 'attached_file', 'decision'];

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

    /**
     * Every problem of a definition, without throwing (the Studio shows each
     * next to its place): "path: message" strings, empty when it is fine.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $icons
     * @param  list<string>  $existingKeys
     * @return list<string>
     */
    public static function problemsOf(array $data, array $icons, array $existingKeys): array
    {
        unset($data['$schema']);
        $definition = new self($data);
        try {
            $definition->check($icons, $existingKeys);
        } catch (\TypeError) {
            // A value of the wrong shape deep inside (a list where an object belongs); the listed problems name it.
            $definition->problems[] = 'blueprint: a value has the wrong shape (a list or text where an object belongs).';
        }

        return array_values(array_unique($definition->problems));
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
        foreach ($entities as $name => $entity) {
            $children = $entity['blocks']['portal']['children'] ?? null;
            if (is_array($entity['blocks']['portal'] ?? null) && $children !== null) {
                $this->portalChildren("entities.{$name}.blocks.portal.children", (string) $name, $children, $entities);
            }
        }
        // VB-5d-3: whitelisted automations (AutomationCheck).
        array_push($this->problems, ...AutomationCheck::problems($entities));
        // A posting key named by two entities needs the same kind of account in both.
        $postingTypes = [];
        foreach ($entities as $name => $entity) {
            foreach (['debit', 'credit'] as $side) {
                $key = $entity['blocks']['ledger_posting'][$side] ?? null;
                if (is_array($key) && is_string($key['key'] ?? null)) {
                    if (isset($postingTypes[$key['key']]) && $postingTypes[$key['key']] !== ($key['type'] ?? null)) {
                        $this->problems[] = "entities.{$name}.blocks.ledger_posting.{$side}: the key \"{$key['key']}\" has another type in another entity; use another key.";
                    }
                    $postingTypes[$key['key']] ??= $key['type'] ?? null;
                }
            }
        }
        foreach ((array) ($d['rules'] ?? []) as $index => $rule) {
            $where = "rules.{$index}";
            if (! is_string($rule['name'] ?? null) || ! preg_match('/^[a-z][a-z0-9_]*$/', $rule['name'])) {
                $this->problems[] = "{$where}.name: snake_case.";
            } elseif ($rule['name'] === 'file_max_kb' || str_ends_with($rule['name'], '_number_prefix') || str_ends_with($rule['name'], '_approval_above')) {
                $this->problems[] = "{$where}.name: file_max_kb, *_number_prefix and *_approval_above belong to the blocks.";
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
            $this->problems[] = "{$where}: ".implode(', ', self::RESERVED_ENTITIES).' are the blocks\' own tables; choose another name.';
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

        if ($on('approval')) {
            $this->approval("{$where}.blocks.approval", $options('approval'), $on('workflow') ? $options('workflow') : null, $fields);
        }
        if ($on('portal')) {
            $this->portal("{$where}.blocks.portal", $options('portal'), $on('workflow') ? $options('workflow') : null, $fields);
        }
        if ($on('ledger_posting')) {
            $this->ledgerPosting("{$where}.blocks.ledger_posting", $options('ledger_posting'), $on('workflow') ? $options('workflow') : null, $fields);
        }
    }

    /**
     * The portal block: how people relate to the record, the fields they see, the states it is shown in.
     *
     * @param  array<string, mixed>  $portal  @param  array<string, mixed>|null  $workflow  @param  array<string, mixed>  $fields
     */
    private function portal(string $at, array $portal, ?array $workflow, array $fields): void
    {
        foreach (array_keys($portal) as $option) {
            if (! in_array($option, ['relations', 'details', 'states', 'children'], true)) {
                $this->problems[] = "{$at}.{$option}: one of relations, details, states, children.";
            }
        }
        $relations = $portal['relations'] ?? ['self'];
        if (! is_array($relations) || $relations === [] || array_filter($relations, fn ($relation) => ! is_string($relation) || ! preg_match('/^[a-z][a-z0-9_]{0,29}$/', $relation)) !== []) {
            $this->problems[] = "{$at}.relations: a list of snake_case words, like [\"self\"] or [\"guardian\"].";
        }
        foreach ((array) ($portal['details'] ?? []) as $field) {
            $type = $fields[$field]['type'] ?? null;
            if ($type === null) {
                $this->problems[] = "{$at}.details.{$field}: a field of the entity.";
            } elseif (in_array($type, ['belongs_to', 'employee'], true)) {
                $this->problems[] = "{$at}.details.{$field}: a link is not shown in the portal yet; choose a field with its own value.";
            }
        }
        if (isset($portal['states'])) {
            if ($workflow === null) {
                $this->problems[] = "{$at}.states: needs the workflow block.";
            } elseif (! is_array($portal['states']) || $portal['states'] === [] || array_diff($portal['states'], array_keys((array) ($workflow['states'] ?? []))) !== []) {
                $this->problems[] = "{$at}.states: one or more of the workflow's states.";
            }
        }
    }

    /**
     * A portal record's child records shown to the person (VB-2b): entities that link to it
     * (belongs_to; "via" names the link when there are several), the fields shown and the
     * states they are shown in.
     *
     * @param  array<mixed>  $children  @param  array<string, mixed>  $entities
     */
    private function portalChildren(string $at, string $parent, mixed $children, array $entities): void
    {
        if (! is_array($children) || $children === [] || array_is_list($children)) {
            $this->problems[] = "{$at}: an object of the entities shown under it, like {\"due\": {\"details\": [\"amount\"]}}.";

            return;
        }
        foreach ($children as $child => $options) {
            $here = "{$at}.{$child}";
            $spec = $entities[$child] ?? null;
            if (! is_array($spec) || $child === $parent) {
                $this->problems[] = "{$here}: another entity of the module.";

                continue;
            }
            if (! is_array($options)) {
                $this->problems[] = "{$here}: an object (details, states, via).";

                continue;
            }
            foreach (array_keys($options) as $option) {
                if (! in_array($option, ['details', 'states', 'via'], true)) {
                    $this->problems[] = "{$here}.{$option}: one of details, states, via.";
                }
            }
            $fields = (array) ($spec['fields'] ?? []);
            $links = array_keys(array_filter($fields, fn ($field) => ($field['type'] ?? null) === 'belongs_to' && ($field['entity'] ?? null) === $parent));
            if (isset($options['via'])) {
                if (! in_array($options['via'], $links, true)) {
                    $this->problems[] = "{$here}.via: a link (belongs_to) of {$child} to {$parent}.";
                }
            } elseif ($links === []) {
                $this->problems[] = "{$here}: {$child} has no link (belongs_to) to {$parent}.";
            } elseif (count($links) > 1) {
                $this->problems[] = "{$here}.via: {$child} links to {$parent} more than once; name the link (".implode(', ', $links).').';
            }
            $details = $options['details'] ?? null;
            if ($details !== null && (! is_array($details) || $details === [])) {
                $this->problems[] = "{$here}.details: a list of the fields shown.";
            }
            foreach ((array) $details as $field) {
                $type = $fields[$field]['type'] ?? null;
                if ($type === null) {
                    $this->problems[] = "{$here}.details.{$field}: a field of {$child}.";
                } elseif (in_array($type, ['belongs_to', 'employee'], true)) {
                    $this->problems[] = "{$here}.details.{$field}: a link is not shown in the portal yet; choose a field with its own value.";
                }
            }
            if (isset($options['states'])) {
                $workflow = $spec['blocks']['workflow'] ?? null;
                if (! is_array($workflow)) {
                    $this->problems[] = "{$here}.states: {$child} needs the workflow block.";
                } elseif (! is_array($options['states']) || $options['states'] === [] || array_diff($options['states'], array_keys((array) ($workflow['states'] ?? []))) !== []) {
                    $this->problems[] = "{$here}.states: one or more of {$child}'s workflow states.";
                }
            }
        }
    }

    /**
     * The ledger_posting block: the module needs accounting; a step that posts, one that posts back,
     * the money field, an optional date field, and the two posting keys the module declares.
     *
     * @param  array<string, mixed>  $ledger  @param  array<string, mixed>|null  $workflow  @param  array<string, mixed>  $fields
     */
    private function ledgerPosting(string $at, array $ledger, ?array $workflow, array $fields): void
    {
        foreach (array_keys($ledger) as $option) {
            if (! in_array($option, ['on', 'reverse_on', 'amount', 'date', 'debit', 'credit'], true)) {
                $this->problems[] = "{$at}.{$option}: one of on, reverse_on, amount, date, debit, credit.";
            }
        }
        if (! in_array('accounting', (array) ($this->data['requires'] ?? []), true)) {
            $this->problems[] = "{$at}: add \"accounting\" to requires (posting goes through Accounting's Ledger).";
        }
        $transitions = is_array($workflow['transitions'] ?? null) ? $workflow['transitions'] : [];
        if ($workflow === null) {
            $this->problems[] = "{$at}: needs the workflow block (a step posts the record).";
        } else {
            if (! is_string($ledger['on'] ?? null) || ! is_array($transitions[$ledger['on']] ?? null)) {
                $this->problems[] = "{$at}.on: the name of the workflow step that posts the record (e.g. approve).";
            }
            $reverse = $ledger['reverse_on'] ?? null;
            if ($reverse !== null && (! is_string($reverse) || ! is_array($transitions[$reverse] ?? null) || $reverse === ($ledger['on'] ?? null)
                || ($transitions[$reverse]['to'] ?? null) === ($transitions[$ledger['on'] ?? '']['to'] ?? false))) {
                $this->problems[] = "{$at}.reverse_on: another workflow step (leading elsewhere) that posts the record back, or leave it out.";
            }
        }
        if (($fields[$ledger['amount'] ?? '']['type'] ?? null) !== 'money') {
            $this->problems[] = "{$at}.amount: a money field of the entity (the amount posted).";
        }
        if (isset($ledger['date']) && ($fields[$ledger['date']]['type'] ?? null) !== 'date') {
            $this->problems[] = "{$at}.date: a date field of the entity, or leave it out (the company's today).";
        }
        $keys = [];
        foreach (['debit', 'credit'] as $side) {
            $key = $ledger[$side] ?? null;
            if (! is_array($key)) {
                $this->problems[] = "{$at}.{$side}: {key, type, label} of the posting key (the company maps it to an account).";

                continue;
            }
            if (! is_string($key['key'] ?? null) || ! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key['key'])) {
                $this->problems[] = "{$at}.{$side}.key: snake_case, up to 40 letters.";
            } else {
                $keys[] = $key['key'];
            }
            if (! in_array($key['type'] ?? null, self::ACCOUNT_TYPES, true)) {
                $this->problems[] = "{$at}.{$side}.type: one of ".implode(', ', self::ACCOUNT_TYPES).'.';
            }
            $this->label($key['label'] ?? null, "{$at}.{$side}.label");
        }
        if (count($keys) === 2 && $keys[0] === $keys[1]) {
            $this->problems[] = "{$at}.credit.key: another key than the debit's.";
        }
    }

    /**
     * The approval block: the workflow steps that decide, and an optional money field with its limit.
     *
     * @param  array<string, mixed>  $approval  @param  array<string, mixed>|null  $workflow  @param  array<string, mixed>  $fields
     */
    private function approval(string $at, array $approval, ?array $workflow, array $fields): void
    {
        foreach (array_keys($approval) as $option) {
            if (! in_array($option, ['approve', 'reject', 'amount'], true)) {
                $this->problems[] = "{$at}.{$option}: one of approve, reject, amount (the limit is a rule each company sets).";
            }
        }
        if ($workflow === null) {
            $this->problems[] = "{$at}: needs the workflow block (approval decides on its steps).";

            return;
        }
        $transitions = is_array($workflow['transitions'] ?? null) ? $workflow['transitions'] : [];
        $approve = $approval['approve'] ?? 'approve';
        $reject = array_key_exists('reject', $approval) ? $approval['reject'] : (isset($transitions['reject']) ? 'reject' : null);
        if (! is_string($approve) || ! is_array($transitions[$approve] ?? null)) {
            $this->problems[] = "{$at}.approve: the name of a workflow step (the one that approves).";
            $approve = null;
        }
        if ($reject !== null && (! is_string($reject) || ! is_array($transitions[$reject] ?? null) || $reject === $approve)) {
            $this->problems[] = "{$at}.reject: the name of another workflow step (the one that turns it down), or null.";
            $reject = null;
        }
        foreach (array_filter([$approve, $reject]) as $step) {
            if (($transitions[$step]['permission'] ?? 'approve') !== 'approve') {
                $this->problems[] = "{$at}: the step \"{$step}\" decides, so its permission is approve; leave it out or write approve.";
            }
            if (($transitions[$step]['not_by_maker'] ?? true) !== true) {
                $this->problems[] = "{$at}: the step \"{$step}\" decides, so it is never by the maker; leave not_by_maker out or true.";
            }
        }
        if ($approve !== null && $reject !== null && array_diff((array) ($transitions[$reject]['from'] ?? []), (array) ($transitions[$approve]['from'] ?? [])) !== []) {
            $this->problems[] = "{$at}.reject: starts only from the states approve starts from.";
        }
        if ($approve !== null) {
            $waiting = (array) ($transitions[$approve]['from'] ?? []);
            $sends = array_filter($transitions, fn ($transition) => is_array($transition) && in_array($transition['to'] ?? null, $waiting, true));
            if ($sends === []) {
                $this->problems[] = "{$at}.approve: no step sends a record to where approve starts; add one (e.g. submit).";
            }
        }
        $amount = $approval['amount'] ?? null;
        if ($amount !== null && ($fields[$amount]['type'] ?? null) !== 'money') {
            $this->problems[] = "{$at}.amount: a money field of the entity (records at or under the limit rule are approved on sending).";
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
            $approval = $options('approval');
            if ($approval !== null) {
                // The steps that decide always need the approve permission and someone other than the maker.
                $approve = $approval['approve'] ?? 'approve';
                $reject = array_key_exists('reject', $approval) ? $approval['reject'] : (isset($workflow['transitions']['reject']) ? 'reject' : null);
                foreach (array_filter([$approve, $reject]) as $step) {
                    $workflow['transitions'][$step]['permission'] = 'approve';
                    $workflow['transitions'][$step]['not_by_maker'] = true;
                }
                $amount = $approval['amount'] ?? null;
                $waiting = array_values((array) $workflow['transitions'][$approve]['from']);
                $approved = $workflow['transitions'][$approve]['to'];
                // Kept as decided: no change or removal while waiting, once approved and in every
                // state after that, except a state a record is sent for approval from again.
                $after = [$approved];
                for ($i = 0; $i < count($after); $i++) {
                    foreach ($workflow['transitions'] as $transition) {
                        if (in_array($after[$i], (array) $transition['from'], true) && ! in_array($transition['to'], $after, true)) {
                            $after[] = $transition['to'];
                        }
                    }
                }
                $senders = [];
                foreach ($workflow['transitions'] as $transition) {
                    if (in_array($transition['to'], $waiting, true)) {
                        $senders = [...$senders, ...(array) $transition['from']];
                    }
                }
                $approval = [
                    'approve' => $approve, 'reject' => $reject,
                    'waiting' => $waiting,
                    'approved' => $approved,
                    'frozen' => array_values(array_unique([...array_diff([...$waiting, ...$after], $senders), ...array_map('strval', (array) ($workflow['locked'] ?? []))])),
                    'amount' => $amount, 'column' => $amount === null ? null : "{$amount}_minor",
                    'rule' => $amount === null ? null : "{$name}_approval_above",
                ];
            }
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
                'approval' => $approval,
                'portal' => ($portal = $options('portal')) === null ? null : [
                    'key' => "{$this->data['key']}.{$name}",
                    'relations' => array_values((array) ($portal['relations'] ?? ['self'])),
                    'details' => array_values((array) ($portal['details'] ?? [$entity['title'] ?? array_key_first($entity['fields'])])),
                    'states' => isset($portal['states']) ? array_values((array) $portal['states']) : null,
                    // Child records shown to the person (VB-2b): entity => via (the link field), details, states.
                    'children' => array_map(fn (string $child, array $options) => [
                        'entity' => $child,
                        'via' => $options['via'] ?? array_key_first(array_filter($this->data['entities'][$child]['fields'], fn ($field) => ($field['type'] ?? null) === 'belongs_to' && ($field['entity'] ?? null) === $name)),
                        'details' => array_values((array) ($options['details'] ?? [$this->data['entities'][$child]['title'] ?? array_key_first($this->data['entities'][$child]['fields'])])),
                        'states' => isset($options['states']) ? array_values((array) $options['states']) : null,
                    ], array_keys((array) ($portal['children'] ?? [])), array_values((array) ($portal['children'] ?? []))),
                ],
                'ledger_posting' => ($ledger = $options('ledger_posting')) === null ? null : [
                    'on' => $ledger['on'], 'posts_at' => $workflow['transitions'][$ledger['on']]['to'],
                    'reverse_on' => $ledger['reverse_on'] ?? null,
                    'reverses_at' => isset($ledger['reverse_on']) ? $workflow['transitions'][$ledger['reverse_on']]['to'] : null,
                    'amount' => $ledger['amount'], 'column' => "{$ledger['amount']}_minor", 'date' => $ledger['date'] ?? null,
                    'debit' => ['key' => "{$this->data['key']}.{$ledger['debit']['key']}", 'name' => $ledger['debit']['key'], 'type' => $ledger['debit']['type'], 'label' => $ledger['debit']['label']],
                    'credit' => ['key' => "{$this->data['key']}.{$ledger['credit']['key']}", 'name' => $ledger['credit']['key'], 'type' => $ledger['credit']['type'], 'label' => $ledger['credit']['label']],
                ],
            ];
            $entity['automations'] = AutomationCheck::normalise((array) ($this->source['entities'][$name] ?? $entity), (array) ($this->source['entities'] ?? []));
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
