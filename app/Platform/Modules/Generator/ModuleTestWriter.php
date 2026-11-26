<?php

namespace App\Platform\Modules\Generator;

/**
 * A generated module's Pest tests: per entity the happy path (made once per
 * op id, listed, searched, read, changed with its version, a stale version
 * refused, removed), unique values, links in use; then validation, the
 * permission, the module off and another company's records. Sample values
 * are made from each field's type.
 */
final class ModuleTestWriter
{
    public function __construct(private ModuleDefinition $definition) {}

    public function test(): string
    {
        $key = $this->definition->key();
        $studly = $this->definition->studly();
        $slug = $this->definition->slug();
        $entities = $this->ordered();
        $needsEmployee = $this->hasType('employee');
        $modules = implode(', ', array_map(fn ($module) => "'{$module}'", [...$this->definition->data['requires'], $key]));
        $payload = lcfirst($studly).'Payload';

        $records = '';
        foreach ($entities as $entity) {
            $path = str_replace('_', '-', $entity['plural_name']);
            $records .= "\n    \$this->records['{$entity['name']}'] = \$this->asToken(\$this->token)->postJson((\$this->api)('{$path}'), {$payload}(\$this, '{$entity['name']}', 1))->assertCreated()->json('data');";
        }
        $employee = $needsEmployee ? "\n    \$this->employee = hireVia(\$this, \$this->token, \$this->w->c1)->assertCreated()->json('data');" : '';

        $cases = '';
        foreach ($entities as $entity) {
            $cases .= $this->entityTest($entity, $payload);
            $cases .= $this->workflowTest($entity, $payload);
            $cases .= $this->attachmentsTest($entity, $payload);
        }
        $checker = '';
        if ($this->definition->uses('workflow')) {
            $checks = implode(', ', array_map(fn ($permission) => "'{$key}.{$permission}'", ['view', 'manage', ...($this->definition->needsApprove() ? ['approve'] : [])]));
            $checker = "\n    // Someone other than the maker, who may also approve.\n    \$this->checker = orgToken(staffWithRoles(\$this->w->c1, makeRole(\$this->w->c1, [{$checks}], 'Checker')), \$this->w->c1);";
        }
        $fileUses = $this->definition->uses('attachments') ? "use Illuminate\\Http\\UploadedFile;\nuse Illuminate\\Support\\Facades\\Storage;\n" : '';
        $required = [];
        foreach ($entities as $entity) {
            foreach ($entity['fields'] as $field) {
                if ($field['required']) {
                    $required[$entity['name']][] = $field['type'] === 'translatable' ? "{$field['column']}" : $field['column'];
                }
            }
        }
        $first = $entities[0];
        $firstPath = str_replace('_', '-', $first['plural_name']);
        $validation = isset($required[$first['name']])
            ? "\$this->asToken(\$this->token)->postJson((\$this->api)('{$firstPath}'), [])->assertUnprocessable()->assertJsonValidationErrors(".var_export($required[$first['name']], true).');'
            : "\$this->asToken(\$this->token)->postJson((\$this->api)('{$firstPath}'), [...{$payload}(\$this, '{$first['name']}', 5), 'organization_id' => 'x'])->assertUnprocessable();";
        $functions = $this->payloadFunction($payload);

        return <<<PHP
<?php

use Carbon\CarbonImmutable;
{$fileUses}
/*
 * {$this->definition->data['name']['en']} (made by make:erp-module): each entity made once per tap, listed,
 * searched, read, changed with its version and removed; validation, the permission, the module off,
 * and another company's records. Grow these tests with the module.
 */

beforeEach(function () {
    \$this->travelTo(CarbonImmutable::parse('2026-11-02 04:00:00', 'UTC'));
    config(['tenancy.throttle.sensitive' => 1000]);
    \$this->w = tenancyWorld();
    // A plan with every module (a new module is in no listed plan until someone adds it).
    setPlan(\$this->w->g1, 'business');
    foreach ([{$modules}] as \$module) {
        toggles()->enable(\$this->w->g1, \$module, 'Test setup');
    }
    \$this->owner = createMember(\$this->w->c1);
    \$this->token = orgToken(\$this->owner, \$this->w->c1);
    \$this->viewer = orgToken(staffWithRoles(\$this->w->c1, makeRole(\$this->w->c1, ['{$key}.view'], 'Viewer')), \$this->w->c1);{$checker}
    \$this->api = fn (string \$path, \$unit = null) => '/api/organizations/'.(\$unit ?? \$this->w->c1)->id."/{$slug}/{\$path}";{$employee}
    \$this->records = [];{$records}
});
{$cases}
it('checks what is sent, keeps writing to managers, and answers 403 with the module off', function () {
    {$validation}
    \$this->asToken(\$this->viewer)->postJson((\$this->api)('{$firstPath}'), {$payload}(\$this, '{$first['name']}', 6))->assertForbidden();
    \$this->asToken(\$this->viewer)->getJson((\$this->api)('setup'))->assertOk()->assertJsonPath('data.can.manage', false);
    \$this->asToken(\$this->token)->getJson((\$this->api)('setup'))->assertOk()->assertJsonPath('data.can.manage', true);

    toggles()->disable(\$this->w->c1, '{$key}', 'Test');
    \$this->asToken(\$this->token)->getJson((\$this->api)('{$firstPath}'))->assertForbidden();
});

it('never shows or changes another company\'s records', function () {
    \$record = \$this->records['{$first['name']}'];
    \$other = orgToken(createMember(\$this->w->c2), \$this->w->c2);
    \$this->asToken(\$other)->getJson((\$this->api)("{$firstPath}/{\$record['id']}", \$this->w->c2))->assertNotFound();
    \$this->asToken(\$other)->patchJson((\$this->api)("{$firstPath}/{\$record['id']}", \$this->w->c2), ['base_version' => 1])->assertNotFound();
    \$this->asToken(\$other)->getJson((\$this->api)("{$firstPath}/{\$record['id']}"))->assertNotFound();
});
{$functions}
PHP;
    }

    /** @param  array<string, mixed>  $entity */
    private function entityTest(array $entity, string $payload): string
    {
        $path = str_replace('_', '-', $entity['plural_name']);
        $title = $entity['fields'][$entity['title']];
        $changed = $title['type'] === 'translatable' ? "['en' => 'Changed', 'bn' => 'বদল']" : "'Changed'";
        $changedCheck = $title['type'] === 'translatable' ? "\$changed['{$title['column']}']['en']" : "\$changed['{$title['column']}']";
        $search = '';
        if ($entity['search'] !== []) {
            $column = $entity['fields'][$entity['search'][0]]['column'];
            $search = "\n    \$found = \$this->asToken(\$this->viewer)->getJson((\$this->api)('{$path}?q='.urlencode(mb_substr((string) \$made['{$column}'], 0, 6))))->assertOk()->json('data');\n    expect(collect(\$found)->pluck('id'))->toContain(\$made['id']);";
        }
        $unique = '';
        foreach ($entity['fields'] as $field) {
            if ($field['unique']) {
                $unique .= "\n    \$this->asToken(\$this->token)->postJson((\$this->api)('{$path}'), {$payload}(\$this, '{$entity['name']}', 2))->assertUnprocessable()->assertJsonValidationErrors('{$field['column']}');";
            }
        }
        $users = [];
        foreach ($this->definition->entities() as $other) {
            foreach ($other['fields'] as $field) {
                if ($field['type'] === 'belongs_to' && $field['entity'] === $entity['name']) {
                    $users[] = $other;
                }
            }
        }
        $removal = $users === []
            ? "\n    \$this->asToken(\$this->token)->deleteJson((\$this->api)(\"{$path}/{\$made['id']}?base_version=2\"))->assertNoContent();\n    \$this->asToken(\$this->token)->getJson((\$this->api)(\"{$path}/{\$made['id']}\"))->assertNotFound();"
            : "\n    // Records of other entities link to the first one: it stays.\n    \$first = \$this->records['{$entity['name']}'];\n    \$this->asToken(\$this->token)->deleteJson((\$this->api)(\"{$path}/{\$first['id']}?base_version=1\"))->assertStatus(409)->assertJsonPath('code', 'in_use');\n    \$this->asToken(\$this->token)->deleteJson((\$this->api)(\"{$path}/{\$made['id']}?base_version=2\"))->assertNoContent();";
        if (($numbering = $entity['blocks']['numbering']) !== null) {
            // A number from the prefix rule, the year and the count; never the same twice; found by search.
            $unique .= "\n    expect(\$made['number'])->toMatch('/^{$numbering['prefix']}-2026-\\d{5}$/')->not->toBe(\$this->records['{$entity['name']}']['number']);"
                ."\n    expect(collect(\$this->asToken(\$this->viewer)->getJson((\$this->api)('{$path}?q='.urlencode(\$made['number'])))->assertOk()->json('data'))->pluck('id')->all())->toBe([\$made['id']]);";
        }
        $label = $entity['plural']['en'];

        return <<<PHP

it('keeps {$label}: made once per tap, listed, read, changed with their version, removed', function () {
    \$made = \$this->asToken(\$this->token)->postJson((\$this->api)('{$path}'), [...{$payload}(\$this, '{$entity['name']}', 2), 'op_id' => 'tap-{$entity['name']}'])->assertCreated()->json('data');
    \$this->asToken(\$this->token)->postJson((\$this->api)('{$path}'), [...{$payload}(\$this, '{$entity['name']}', 2), 'op_id' => 'tap-{$entity['name']}'])->assertOk()->assertJsonPath('data.id', \$made['id']);{$unique}
    expect(collect(\$this->asToken(\$this->viewer)->getJson((\$this->api)('{$path}'))->assertOk()->json('data'))->pluck('id'))->toContain(\$made['id']);{$search}
    \$this->asToken(\$this->viewer)->getJson((\$this->api)("{$path}/{\$made['id']}"))->assertOk()->assertJsonPath('data.version', 1);

    \$changed = \$this->asToken(\$this->token)->patchJson((\$this->api)("{$path}/{\$made['id']}"), ['{$title['column']}' => {$changed}, 'base_version' => 1])->assertOk()->json('data');
    expect({$changedCheck})->toBe('Changed')->and(\$changed['version'])->toBe(2);
    \$this->asToken(\$this->token)->patchJson((\$this->api)("{$path}/{\$made['id']}"), ['{$title['column']}' => {$changed}, 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    \$this->asToken(\$this->viewer)->deleteJson((\$this->api)("{$path}/{\$made['id']}?base_version=2"))->assertForbidden();{$removal}
});

PHP;
    }

    /**
     * The workflow walked from its first state along the first new step each time, until
     * it locks or no step is left: each step with its permission, the maker refused where
     * the step says so, a stale version and a step from the wrong state refused, and a
     * locked record kept as it is.
     *
     * @param  array<string, mixed>  $entity
     */
    private function workflowTest(array $entity, string $payload): string
    {
        if (($workflow = $entity['blocks']['workflow']) === null) {
            return '';
        }
        $path = str_replace('_', '-', $entity['plural_name']);
        $steps = $workflow['transitions'];
        $walk = [];
        $state = $workflow['start'];
        $seen = [$state];
        while (count($walk) < 8 && ! in_array($state, $workflow['locked'], true)) {
            $next = null;
            foreach ($steps as $name => $step) {
                if (in_array($state, $step['from'], true) && ! in_array($step['to'], $seen, true)) {
                    $next = $name;
                    break;
                }
            }
            if ($next === null) {
                break;
            }
            $walk[] = $next;
            $state = $steps[$next]['to'];
            $seen[] = $state;
        }
        $step = fn (string $token, string $name, string $version) => "\$this->asToken(\$this->{$token})->postJson((\$this->api)(\"{$path}/{\$made['id']}/steps/{$name}\"), ['base_version' => {$version}])";
        $body = '';
        $wrong = array_key_first(array_filter($steps, fn (array $step) => ! in_array($workflow['start'], $step['from'], true)));
        if ($wrong !== null) {
            $body .= "\n    ".$step('token', (string) $wrong, '1')."->assertStatus(409)->assertJsonPath('code', 'wrong_status');";
        }
        foreach ($walk as $index => $name) {
            $rule = $steps[$name];
            $actor = $rule['permission'] === 'approve' || $rule['not_by_maker'] ? 'checker' : 'token';
            if ($index === 0) {
                $body .= "\n    ".$step('viewer', $name, "\$made['version']").'->assertForbidden();';
            }
            if ($rule['not_by_maker']) {
                $body .= "\n    ".$step('token', $name, "\$made['version']")."->assertForbidden()->assertJsonPath('code', 'not_by_maker');";
            }
            $body .= "\n    \$made = ".$step($actor, $name, "\$made['version']")."->assertOk()->json('data');\n    expect(\$made['status'])->toBe('{$rule['to']}');";
            if ($index === 0) {
                $body .= "\n    ".$step($actor, $name, '1')."->assertStatus(409)->assertJsonPath('code', 'version_conflict');";
            }
        }
        if (in_array($state, $workflow['locked'], true)) {
            $title = $entity['fields'][$entity['title']];
            $changed = $title['type'] === 'translatable' ? "['en' => 'Changed', 'bn' => 'বদল']" : "'Changed'";
            $body .= "\n    // Locked: kept as it is.\n    \$this->asToken(\$this->token)->patchJson((\$this->api)(\"{$path}/{\$made['id']}\"), ['{$title['column']}' => {$changed}, 'base_version' => \$made['version']])->assertStatus(409)->assertJsonPath('code', 'locked');"
                ."\n    \$this->asToken(\$this->token)->deleteJson((\$this->api)(\"{$path}/{\$made['id']}?base_version={\$made['version']}\"))->assertStatus(409)->assertJsonPath('code', 'locked');";
            if ($entity['blocks']['attachments'] !== null) {
                $body .= "\n    Storage::fake('local');\n    \$this->asToken(\$this->token)->post((\$this->api)(\"{$path}/{\$made['id']}/files\"), ['file' => UploadedFile::fake()->create('Paper.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('code', 'locked');";
            }
        }
        $label = $entity['plural']['en'];

        return <<<PHP

it('moves {$label} through their steps, each with its permission', function () {
    \$made = \$this->asToken(\$this->token)->postJson((\$this->api)('{$path}'), {$payload}(\$this, '{$entity['name']}', 3))->assertCreated()->json('data');
    expect(\$made['status'])->toBe('{$workflow['start']}');{$body}
});

PHP;
    }

    /**
     * Papers on a record: added, listed, opened only by a signed link, checked by type and
     * size, kept to managers and to the company.
     *
     * @param  array<string, mixed>  $entity
     */
    private function attachmentsTest(array $entity, string $payload): string
    {
        if ($entity['blocks']['attachments'] === null) {
            return '';
        }
        $path = str_replace('_', '-', $entity['plural_name']);
        $label = $entity['plural']['en'];

        return <<<PHP

it('keeps papers on {$label}: private, opened by a short-lived signed link, checked', function () {
    Storage::fake('local');
    \$made = \$this->asToken(\$this->token)->postJson((\$this->api)('{$path}'), {$payload}(\$this, '{$entity['name']}', 4))->assertCreated()->json('data');
    \$files = (\$this->api)("{$path}/{\$made['id']}/files");
    \$upload = fn (string \$token, UploadedFile \$file) => \$this->asToken(\$token)->post(\$files, ['file' => \$file, 'title' => 'Paper'], ['Accept' => 'application/json']);

    \$added = \$upload(\$this->token, UploadedFile::fake()->create('Paper.pdf', 200, 'application/pdf'))->assertCreated()->json('data');
    expect(collect(\$this->asToken(\$this->viewer)->getJson(\$files)->assertOk()->json('data'))->pluck('id')->all())->toBe([\$added['id']]);
    \$link = \$this->asToken(\$this->viewer)->getJson("{\$files}/{\$added['id']}/link")->assertOk()->json('data');
    expect(\$link['expires_in_minutes'])->toBe(5);
    \$this->get(\$link['url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    \$this->get(str_replace('signature=', 'signature=0', \$link['url']))->assertForbidden();

    \$upload(\$this->token, UploadedFile::fake()->create('evil.svg', 10, 'image/svg+xml'))->assertUnprocessable()->assertJsonValidationErrors('file');
    \$upload(\$this->token, UploadedFile::fake()->create('fake.pdf', 10, 'text/html'))->assertUnprocessable()->assertJsonValidationErrors('file');
    \$upload(\$this->token, UploadedFile::fake()->create('huge.pdf', 6000, 'application/pdf'))->assertUnprocessable()->assertJsonValidationErrors('file');
    \$upload(\$this->viewer, UploadedFile::fake()->create('Paper.pdf', 20, 'application/pdf'))->assertForbidden();

    \$other = orgToken(createMember(\$this->w->c2), \$this->w->c2);
    \$this->asToken(\$other)->getJson((\$this->api)("{$path}/{\$made['id']}/files", \$this->w->c2))->assertNotFound();

    \$this->asToken(\$this->token)->deleteJson("{\$files}/{\$added['id']}")->assertNoContent();
    expect(\$this->asToken(\$this->viewer)->getJson(\$files)->assertOk()->json('data'))->toBe([]);
});

PHP;
    }

    private function payloadFunction(string $name): string
    {
        $cases = '';
        foreach ($this->definition->entities() as $entity) {
            $values = [];
            foreach ($entity['fields'] as $field) {
                $column = $field['column'];
                $max = $field['max'] ?? 150;
                $values[] = "'{$column}' => ".match ($field['type']) {
                    'text' => "mb_substr('".str_replace("'", '', $entity['label']['en'])." {$field['name']} '.\$n, 0, {$max})",
                    'long_text' => "'Notes '.\$n",
                    'translatable' => "['en' => mb_substr('".str_replace("'", '', $entity['label']['en'])." '.\$n, 0, {$max}), 'bn' => 'নমুনা '.\$n]",
                    'integer' => '40 + $n',
                    'quantity' => '2500 * $n',
                    'money' => '125050 * $n',
                    'date' => "'2026-10-'.str_pad((string) min(28, \$n + 10), 2, '0', STR_PAD_LEFT)",
                    'boolean' => 'true',
                    'enum' => var_export((string) array_key_first($field['options']), true),
                    'belongs_to' => "\$test->records['{$field['entity']}']['id']",
                    'employee' => "\$test->employee['id']",
                };
            }
            $body = implode(",\n            ", $values);
            $cases .= "\n        '{$entity['name']}' => [\n            {$body},\n        ],";
        }

        return <<<PHP

/** A full, valid record of an entity; \$n makes text values differ. */
function {$name}(\$test, string \$entity, int \$n): array
{
    return match (\$entity) {{$cases}
    };
}

PHP;
    }

    /**
     * Entities in an order where each comes after the ones it links to.
     *
     * @return list<array<string, mixed>>
     */
    private function ordered(): array
    {
        $entities = $this->definition->entities();
        $done = [];
        $order = [];
        while (count($order) < count($entities)) {
            $before = count($order);
            foreach ($entities as $name => $entity) {
                if (isset($done[$name])) {
                    continue;
                }
                $needs = array_filter(array_map(fn ($field) => $field['type'] === 'belongs_to' ? $field['entity'] : null, $entity['fields']));
                if (array_diff($needs, array_keys($done)) === []) {
                    $done[$name] = true;
                    $order[] = $entity;
                }
            }
            if (count($order) === $before) {
                throw new \InvalidArgumentException('Entities link to each other in a circle; one link must be optional and made later.');
            }
        }

        return $order;
    }

    private function hasType(string $type): bool
    {
        foreach ($this->definition->entities() as $entity) {
            foreach ($entity['fields'] as $field) {
                if ($field['type'] === $type) {
                    return true;
                }
            }
        }

        return false;
    }
}
