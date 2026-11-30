<?php

namespace App\Platform\Modules\Generator;

/**
 * An entity's automations (VB-5d-3), checked and normalised for
 * ModuleDefinition. Only whitelisted actions, never code:
 *
 *   automations   [{when, do}], at most 10 per entity, 5 actions each
 *     when        {on: created} | {on: step, step: a workflow step}
 *                 | {on: state, state: a workflow state}
 *     do          {action: set_field, field, value}: a constant of the
 *                   field's type ("today" for a date); not a unique field,
 *                   nor the money/date the books or approval read
 *                 {action: notify, to: maker|submitter|approvers,
 *                   message: {en, bn}}: submitter needs approval, approvers
 *                   a step with the approve permission
 *                 {action: create_record, entity: one of this module's,
 *                   link: its belongs_to field to this entity (optional),
 *                   fields: {field: {value} | {from: a field of this entity
 *                   of the same type}}}: every required field given
 *
 * What an automation changes or makes never starts another automation
 * (no chains); the runtime runs them inside the step's own transaction.
 */
final class AutomationCheck
{
    public const MAX_AUTOMATIONS = 10;

    public const MAX_ACTIONS = 5;

    public const ACTIONS = ['set_field', 'notify', 'create_record'];

    public const RECIPIENTS = ['maker', 'submitter', 'approvers'];

    /** Field types a constant can be given for. */
    private const VALUE_TYPES = ['text', 'long_text', 'integer', 'quantity', 'money', 'date', 'boolean', 'enum'];

    /** @var list<string> */
    private array $problems = [];

    /**
     * @param  array<string, array<string, mixed>>  $entities  as given (before defaults)
     */
    private function __construct(private array $entities, private bool $approvers) {}

    /**
     * Every problem of every entity's automations.
     *
     * @param  array<string, mixed>  $entities
     * @return list<string>
     */
    public static function problems(array $entities): array
    {
        $approvers = false;
        foreach ($entities as $entity) {
            $blocks = (array) ($entity['blocks'] ?? []);
            if (($blocks['approval'] ?? false) !== false && ($blocks['approval'] ?? null) !== null) {
                $approvers = true;
            }
            foreach ((array) ($blocks['workflow']['transitions'] ?? []) as $transition) {
                if (is_array($transition) && ($transition['permission'] ?? null) === 'approve') {
                    $approvers = true;
                }
            }
        }
        $check = new self(array_map(fn ($entity) => (array) $entity, $entities), $approvers);
        foreach ($check->entities as $name => $entity) {
            if (array_key_exists('automations', $entity)) {
                $check->entity((string) $name, $entity);
            }
        }

        return $check->problems;
    }

    /**
     * The automations in the shape the runtime reads (field names turned into columns).
     *
     * @param  array<string, mixed>  $entity  as given  @param  array<string, array<string, mixed>>  $entities  as given
     * @return list<array<string, mixed>>
     */
    public static function normalise(array $entity, array $entities): array
    {
        $column = fn (array $fields, string $field) => match ($fields[$field]['type'] ?? null) {
            'quantity' => "{$field}_milli",
            'money' => "{$field}_minor",
            default => $field,
        };
        $fields = (array) ($entity['fields'] ?? []);

        return array_map(fn (array $automation) => [
            'on' => $automation['when']['on'],
            'step' => $automation['when']['step'] ?? null,
            'state' => $automation['when']['state'] ?? null,
            'do' => array_map(function (array $action) use ($fields, $entities, $column) {
                if ($action['action'] === 'set_field') {
                    return ['action' => 'set_field', 'field' => $action['field'], 'column' => $column($fields, $action['field']),
                        'type' => $fields[$action['field']]['type'], 'value' => self::stored($fields[$action['field']]['type'], $action['value'])];
                }
                if ($action['action'] === 'notify') {
                    return ['action' => 'notify', 'to' => $action['to'], 'message' => $action['message']];
                }
                $target = (array) $entities[$action['entity']]['fields'];
                $values = [];
                foreach ((array) ($action['fields'] ?? []) as $field => $spec) {
                    $values[$column($target, (string) $field)] = array_key_exists('from', $spec)
                        ? ['from' => $column($fields, $spec['from'])]
                        : ['value' => self::stored($target[$field]['type'], $spec['value'])];
                }

                return ['action' => 'create_record', 'entity' => $action['entity'], 'link' => $action['link'] ?? null, 'fields' => $values];
            }, array_values($automation['do'])),
        ], array_values((array) ($entity['automations'] ?? [])));
    }

    /** A constant as records keep it (text trimmed). */
    private static function stored(string $type, mixed $value): mixed
    {
        return in_array($type, ['text', 'long_text'], true) ? trim((string) $value) : $value;
    }

    /** @param  array<string, mixed>  $entity */
    private function entity(string $name, array $entity): void
    {
        $at = "entities.{$name}.automations";
        $automations = $entity['automations'];
        if (! is_array($automations) || ! array_is_list($automations)) {
            $this->problems[] = "{$at}: a list of {when, do}.";

            return;
        }
        if (count($automations) > self::MAX_AUTOMATIONS) {
            $this->problems[] = "{$at}: at most ".self::MAX_AUTOMATIONS.' per entity.';
        }
        foreach ($automations as $index => $automation) {
            $here = "{$at}.{$index}";
            if (! is_array($automation)) {
                $this->problems[] = "{$here}: {when, do}.";

                continue;
            }
            $this->when("{$here}.when", $automation['when'] ?? null, $entity);
            $actions = $automation['do'] ?? null;
            if (! is_array($actions) || ! array_is_list($actions) || $actions === []) {
                $this->problems[] = "{$here}.do: a list of one to ".self::MAX_ACTIONS.' actions.';

                continue;
            }
            if (count($actions) > self::MAX_ACTIONS) {
                $this->problems[] = "{$here}.do: at most ".self::MAX_ACTIONS.' actions.';
            }
            foreach ($actions as $number => $action) {
                $this->action("{$here}.do.{$number}", $name, $action, $entity);
            }
        }
    }

    /** @param  array<string, mixed>  $entity */
    private function when(string $at, mixed $when, array $entity): void
    {
        $workflow = $entity['blocks']['workflow'] ?? null;
        $workflow = is_array($workflow) ? $workflow : null;
        $on = is_array($when) ? ($when['on'] ?? null) : null;
        if (! in_array($on, ['created', 'step', 'state'], true)) {
            $this->problems[] = "{$at}.on: created, step or state.";

            return;
        }
        if ($on !== 'created' && $workflow === null) {
            $this->problems[] = "{$at}.on: {$on} needs the workflow block.";

            return;
        }
        $named = fn (string $key, string $list) => is_string($when[$key] ?? null) && array_key_exists($when[$key], (array) ($workflow[$list] ?? []));
        if ($on === 'step' && ! $named('step', 'transitions')) {
            $this->problems[] = "{$at}.step: the name of one of the workflow's steps.";
        }
        if ($on === 'state' && ! $named('state', 'states')) {
            $this->problems[] = "{$at}.state: one of the workflow's states.";
        }
    }

    /** @param  array<string, mixed>  $entity */
    private function action(string $at, string $name, mixed $action, array $entity): void
    {
        $kind = is_array($action) ? ($action['action'] ?? null) : null;
        if (! in_array($kind, self::ACTIONS, true)) {
            $this->problems[] = "{$at}.action: one of ".implode(', ', self::ACTIONS).'.';

            return;
        }
        $fields = (array) ($entity['fields'] ?? []);
        match ($kind) {
            'set_field' => $this->setField($at, $action, $entity, $fields),
            'notify' => $this->notify($at, $action, $entity),
            'create_record' => $this->createRecord($at, $name, $action, $fields),
        };
    }

    /** @param  array<string, mixed>  $action  @param  array<string, mixed>  $entity  @param  array<string, mixed>  $fields */
    private function setField(string $at, array $action, array $entity, array $fields): void
    {
        $field = $action['field'] ?? null;
        $spec = is_string($field) ? ($fields[$field] ?? null) : null;
        if (! is_array($spec)) {
            $this->problems[] = "{$at}.field: one of this entity's fields.";

            return;
        }
        $blocks = (array) ($entity['blocks'] ?? []);
        $guarded = array_filter([
            $blocks['ledger_posting']['amount'] ?? null, $blocks['ledger_posting']['date'] ?? null, $blocks['approval']['amount'] ?? null,
        ], 'is_string');
        if (! empty($spec['unique'])) {
            $this->problems[] = "{$at}.field: \"{$field}\" is unique; an automation cannot set it.";
        } elseif (in_array($field, $guarded, true)) {
            $this->problems[] = "{$at}.field: \"{$field}\" is read by the books or the approval; an automation cannot set it.";
        }
        if (! array_key_exists('value', $action)) {
            $this->problems[] = "{$at}.value: required.";

            return;
        }
        $this->value("{$at}.value", $spec, $action['value']);
    }

    /** @param  array<string, mixed>  $action  @param  array<string, mixed>  $entity */
    private function notify(string $at, array $action, array $entity): void
    {
        $to = $action['to'] ?? null;
        $approval = $entity['blocks']['approval'] ?? null;
        if (! in_array($to, self::RECIPIENTS, true)) {
            $this->problems[] = "{$at}.to: one of ".implode(', ', self::RECIPIENTS).'.';
        } elseif ($to === 'submitter' && ($approval === null || $approval === false)) {
            $this->problems[] = "{$at}.to: submitter needs the approval block (someone sends the record).";
        } elseif ($to === 'approvers' && ! $this->approvers) {
            $this->problems[] = "{$at}.to: approvers needs a step with the approve permission.";
        }
        $message = $action['message'] ?? null;
        if (! is_array($message) || ! is_string($message['en'] ?? null) || trim($message['en']) === '' || ! is_string($message['bn'] ?? null) || trim($message['bn']) === '') {
            $this->problems[] = "{$at}.message: ['en' => …, 'bn' => …], both written.";
        } elseif (mb_strlen($message['en']) > 300 || mb_strlen($message['bn']) > 300) {
            $this->problems[] = "{$at}.message: at most 300 characters in each language.";
        }
    }

    /** @param  array<string, mixed>  $action  @param  array<string, mixed>  $fields */
    private function createRecord(string $at, string $name, array $action, array $fields): void
    {
        $target = $action['entity'] ?? null;
        if (! is_string($target) || ! isset($this->entities[$target])) {
            $this->problems[] = "{$at}.entity: another entity of this module (an automation makes records in its own app only).";

            return;
        }
        $targetFields = (array) ($this->entities[$target]['fields'] ?? []);
        $link = $action['link'] ?? null;
        if ($link !== null && (! is_string($link) || ($targetFields[$link]['type'] ?? null) !== 'belongs_to' || ($targetFields[$link]['entity'] ?? null) !== $name)) {
            $this->problems[] = "{$at}.link: a belongs_to field of {$target} that links to {$name}, or leave it out.";
            $link = null;
        }
        $given = $action['fields'] ?? [];
        if (! is_array($given) || ($given !== [] && array_is_list($given))) {
            $this->problems[] = "{$at}.fields: field => {value} or {from}.";
            $given = [];
        }
        foreach ($given as $field => $spec) {
            $here = "{$at}.fields.{$field}";
            $into = $targetFields[$field] ?? null;
            if (! is_array($into)) {
                $this->problems[] = "{$here}: not a field of {$target}.";

                continue;
            }
            if ($field === $link) {
                $this->problems[] = "{$here}: the link is filled in by the automation; leave it out of fields.";

                continue;
            }
            if (! is_array($spec) || array_key_exists('from', $spec) === array_key_exists('value', $spec)) {
                $this->problems[] = "{$here}: {value: …} or {from: a field of {$name}}.";

                continue;
            }
            if (array_key_exists('value', $spec)) {
                $this->value("{$here}.value", $into, $spec['value']);

                continue;
            }
            $source = is_string($spec['from']) ? ($fields[$spec['from']] ?? null) : null;
            if (! is_array($source)) {
                $this->problems[] = "{$here}.from: one of {$name}'s fields.";
            } elseif (($source['type'] ?? null) !== ($into['type'] ?? null)
                || (($into['type'] ?? null) === 'belongs_to' && ($source['entity'] ?? null) !== ($into['entity'] ?? null))
                || (($into['type'] ?? null) === 'enum' && array_diff(array_keys((array) ($source['options'] ?? [])), array_keys((array) ($into['options'] ?? []))) !== [])) {
                $this->problems[] = "{$here}.from: a field of the same type (an enum with the same options, a link to the same entity).";
            }
        }
        foreach ($targetFields as $field => $spec) {
            if (! empty($spec['required']) && $field !== $link && ! array_key_exists($field, $given)) {
                $this->problems[] = "{$at}.fields: {$target}'s required field \"{$field}\" needs a value or a from.";
            }
            if (! empty($spec['unique']) && array_key_exists($field, $given) && array_key_exists('value', (array) $given[$field])) {
                $this->problems[] = "{$at}.fields.{$field}: unique; a fixed value would be taken the second time.";
            }
        }
    }

    /** A constant for a field: of its type, inside its limits. @param  array<string, mixed>  $spec */
    private function value(string $at, array $spec, mixed $value): void
    {
        $type = $spec['type'] ?? null;
        if (! in_array($type, self::VALUE_TYPES, true)) {
            $this->problems[] = "{$at}: a {$type} field takes no fixed value (use from).";

            return;
        }
        $ok = match ($type) {
            'text' => is_string($value) && trim($value) !== '' && mb_strlen(trim($value)) <= (int) ($spec['max'] ?? 150),
            'long_text' => is_string($value) && trim($value) !== '' && mb_strlen(trim($value)) <= 5000,
            'integer', 'quantity' => is_int($value),
            'money' => is_int($value) && $value >= 0,
            'date' => $value === 'today' || (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
                && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))),
            'boolean' => is_bool($value),
            'enum' => is_string($value) && array_key_exists($value, (array) ($spec['options'] ?? [])),
        };
        if (! $ok) {
            $this->problems[] = "{$at}: ".match ($type) {
                'text', 'long_text' => 'some text, within the field\'s length.',
                'integer', 'quantity' => 'a whole number (a quantity in thousandths).',
                'money' => 'a whole number of minor units, not below 0.',
                'date' => '"today" or a date (YYYY-MM-DD).',
                'boolean' => 'true or false.',
                'enum' => 'one of the field\'s options.',
            };
        }
    }
}
