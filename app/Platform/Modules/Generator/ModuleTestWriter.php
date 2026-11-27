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
        $portalPages = array_values(array_filter($entities, fn ($entity) => ($entity['blocks']['portal']['children'] ?? []) !== []));
        $modules = $this->modulesList();
        $member = lcfirst($studly).'PortalMember';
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
            $cases .= $this->approvalTest($entity, $payload);
            $cases .= $this->ledgerTest($entity, $payload);
            $cases .= $this->portalTest($entity, $payload);
            $cases .= $this->portalPageTest($entity, $payload, $member);
        }
        $checker = '';
        if ($this->definition->uses('workflow')) {
            $checks = implode(', ', array_map(fn ($permission) => "'{$key}.{$permission}'", ['view', 'manage', ...($this->definition->needsApprove() ? ['approve'] : [])]));
            $checker = "\n    // Someone other than the maker, who may also approve.\n    \$this->checker = orgToken(staffWithRoles(\$this->w->c1, makeRole(\$this->w->c1, [{$checks}], 'Checker')), \$this->w->c1);";
        }
        if ($this->definition->uses('approval')) {
            $checker .= "\n    // A second approver (for a record the checker sent).\n    \$this->approver = orgToken(staffWithRoles(\$this->w->c1, makeRole(\$this->w->c1, ['{$key}.view', '{$key}.approve'], 'Approver')), \$this->w->c1);";
        }
        $fileUses = $this->definition->uses('attachments') ? "use Illuminate\\Http\\UploadedFile;\nuse Illuminate\\Support\\Facades\\Storage;\n" : '';
        $accountOf = lcfirst($studly).'AccountOf';
        if ($this->definition->uses('ledger_posting')) {
            $fileUses = "use App\\Platform\\Tenancy\\Scopes\\OrganizationScope;\n".$fileUses."use Modules\\Accounting\\Models\\Account;\nuse Modules\\Accounting\\Models\\Journal;\n";
            $mapped = [];
            foreach ($entities as $entity) {
                if (($ledger = $entity['blocks']['ledger_posting']) !== null) {
                    $mapped[$ledger['debit']['key']] = $ledger['debit']['type'];
                    $mapped[$ledger['credit']['key']] = $ledger['credit']['type'];
                }
            }
            $map = implode(', ', array_map(fn ($postingKey, $type) => "'{$postingKey}' => '{$type}'", array_keys($mapped), $mapped));
            $checker .= "\n    // The company keeps books; the module's posting keys go to accounts of their kind."
                ."\n    setUpBooks(\$this, \$this->token, \$this->w->c1)->assertCreated();"
                ."\n    foreach ([{$map}] as \$postingKey => \$type) {"
                ."\n        \$this->asToken(\$this->token)->putJson(\"/api/organizations/{\$this->w->c1->id}/accounting/posting-accounts/{\$postingKey}\", ['account_id' => {$accountOf}(\$this->w->c1, \$type)])->assertOk();"
                ."\n    }";
        }
        foreach ($entities as $entity) {
            if ($entity['blocks']['portal'] !== null) {
                $fileUses .= "use Modules\\{$studly}\\Portal\\{$entity['class']}Subjects;\n";
            }
        }
        if ($portalPages !== []) {
            $fileUses = "use App\\Models\\User;\nuse App\\Platform\\Portal\\Models\\PortalLink;\nuse App\\Platform\\Tenancy\\Actions\\AddMember;\nuse App\\Platform\\Tenancy\\Enums\\AccessScope;\nuse App\\Platform\\Tenancy\\Enums\\MembershipType;\nuse App\\Platform\\Tenancy\\Models\\Organization;\nuse App\\Platform\\Tenancy\\Models\\OrganizationMembership;\n".$fileUses;
        }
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
        if ($portalPages !== []) {
            $functions .= <<<PHP

/** A portal member of the unit, linked to the given records of a kind (as the company's invitation would). */
function {$member}(Organization \$at, string \$type, array \$ids, string \$relation = 'self'): string
{
    \$user = User::factory()->create(['email_verified_at' => now()]);
    app(AddMember::class)->handle(\$at, \$user, MembershipType::Portal, AccessScope::Own);
    \$membership = OrganizationMembership::query()->where('user_id', \$user->id)->where('organization_id', \$at->id)->sole();
    foreach (\$ids as \$id) {
        (new PortalLink)->forceFill([
            'organization_id' => \$at->id, 'membership_id' => \$membership->id, 'user_id' => \$user->id,
            'subject_type' => \$type, 'subject_id' => \$id, 'relation' => \$relation, 'status' => PortalLink::ACTIVE, 'linked_via' => 'invitation',
        ])->save();
    }

    return orgToken(\$user, \$at);
}

PHP;
        }
        if ($this->definition->uses('ledger_posting')) {
            $functions .= <<<PHP

/** A usable account of the company of a kind (asset, liability, …), for mapping a posting key. */
function {$accountOf}(\$company, string \$type): string
{
    return (string) Account::inTenantOf(\$company)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', \$company->id)
        ->where('type', \$type)->orderBy('code')->get()->first(fn (Account \$account) => \$account->isPostable())?->getKey();
}

PHP;
        }

        return <<<PHP
<?php

use Carbon\CarbonImmutable;
{$fileUses}
/*
 * {$this->definition->data['name']['en']} (made by make:erp-module): each entity made once per tap, listed,
 * searched, read, changed with its version and removed; validation, the permission, the module off
 * (company and group), another company's records and another partner's clients. Grow these tests
 * with the module.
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
    \$this->asToken(\$this->viewer)->patchJson((\$this->api)("{$firstPath}/{\$this->records['{$first['name']}']['id']}"), ['base_version' => 1])->assertForbidden();
    \$this->asToken(\$this->viewer)->deleteJson((\$this->api)("{$firstPath}/{\$this->records['{$first['name']}']['id']}"))->assertForbidden();
    \$this->asToken(\$this->viewer)->getJson((\$this->api)('setup'))->assertOk()->assertJsonPath('data.can.manage', false);
    \$this->asToken(\$this->token)->getJson((\$this->api)('setup'))->assertOk()->assertJsonPath('data.can.manage', true);

    toggles()->disable(\$this->w->c1, '{$key}', 'Test');
    \$this->asToken(\$this->token)->getJson((\$this->api)('{$firstPath}'))->assertForbidden();
    toggles()->inherit(\$this->w->c1, '{$key}', 'Test');

    // Off at the group: refused for every company below it; the data is kept.
    toggles()->disable(\$this->w->g1, '{$key}', 'Test', confirm: true);
    \$this->asToken(\$this->token)->getJson((\$this->api)('setup'))->assertForbidden();
    \$this->asToken(\$this->token)->postJson((\$this->api)('{$firstPath}'), {$payload}(\$this, '{$first['name']}', 7))->assertForbidden();
    toggles()->enable(\$this->w->g1, '{$key}', 'Test');
    \$this->asToken(\$this->token)->getJson((\$this->api)("{$firstPath}/{\$this->records['{$first['name']}']['id']}"))->assertOk();
});

it('never shows or changes another company\'s records', function () {
    \$record = \$this->records['{$first['name']}'];
    \$other = orgToken(createMember(\$this->w->c2), \$this->w->c2);
    \$this->asToken(\$other)->getJson((\$this->api)("{$firstPath}/{\$record['id']}", \$this->w->c2))->assertNotFound();
    \$this->asToken(\$other)->patchJson((\$this->api)("{$firstPath}/{\$record['id']}", \$this->w->c2), ['base_version' => 1])->assertNotFound();
    \$this->asToken(\$other)->getJson((\$this->api)("{$firstPath}/{\$record['id']}"))->assertNotFound();
});

it('keeps another partner\'s clients apart: they reach nothing of this company', function () {
    // A company of the other partner, with the module on in its own group.
    setPlan(\$this->w->g3, 'business');
    foreach ([{$modules}] as \$module) {
        toggles()->enable(\$this->w->g3, \$module, 'Test setup');
    }
    \$record = \$this->records['{$first['name']}'];
    \$other = orgToken(createMember(\$this->w->c4), \$this->w->c4);
    \$this->asToken(\$other)->getJson((\$this->api)('{$firstPath}'))->assertNotFound();
    \$this->asToken(\$other)->getJson((\$this->api)("{$firstPath}/{\$record['id']}", \$this->w->c4))->assertNotFound();
    \$this->asToken(\$other)->patchJson((\$this->api)("{$firstPath}/{\$record['id']}", \$this->w->c4), ['base_version' => 1])->assertNotFound();
    \$this->asToken(\$other)->deleteJson((\$this->api)("{$firstPath}/{\$record['id']}", \$this->w->c4))->assertNotFound();
    expect(\$this->asToken(\$other)->getJson((\$this->api)('{$firstPath}', \$this->w->c4))->assertOk()->json('data'))->toBe([]);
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
     * Approval: neither the maker nor the one who sent it decides, a viewer cannot, turning down
     * needs a note, the record is kept while waiting and once approved, each decision is kept
     * and, with an amount, a record at or under the limit rule is approved when sent.
     *
     * @param  array<string, mixed>  $entity
     */
    private function approvalTest(array $entity, string $payload): string
    {
        if (($approval = $entity['blocks']['approval']) === null) {
            return '';
        }
        $key = $this->definition->key();
        $workflow = $entity['blocks']['workflow'];
        $path = str_replace('_', '-', $entity['plural_name']);
        // The step that sends a record from where it starts to wait for approval.
        $send = null;
        foreach ($workflow['transitions'] as $name => $transition) {
            if (in_array($workflow['start'], $transition['from'], true) && in_array($transition['to'], $approval['waiting'], true)) {
                $send = $name;
                break;
            }
        }
        if ($send === null) {
            return '';
        }
        $sender = $workflow['transitions'][$send]['permission'] === 'approve' || $workflow['transitions'][$send]['not_by_maker'] ? 'checker' : 'token';
        $waiting = $workflow['transitions'][$send]['to'];
        $step = fn (string $token, string $name, string $record, string $extra = '') => "\$this->asToken(\$this->{$token})->postJson((\$this->api)(\"{$path}/{\${$record}['id']}/steps/{$name}\"), ['base_version' => \${$record}['version']{$extra}])";
        $make = fn (string $record, int $n) => "\${$record} = \$this->asToken(\$this->token)->postJson((\$this->api)('{$path}'), {$payload}(\$this, '{$entity['name']}', {$n}))->assertCreated()->json('data');";
        $title = $entity['fields'][$entity['title']];
        $changed = $title['type'] === 'translatable' ? "['en' => 'Changed', 'bn' => 'বদল']" : "'Changed'";
        $approve = $approval['approve'];
        $body = "\n    ".$make('made', 7)
            ."\n    \$made = ".$step($sender, $send, 'made')."->assertOk()->json('data');\n    expect(\$made['status'])->toBe('{$waiting}');"
            ."\n    // Kept as sent: no change while it waits.\n    \$this->asToken(\$this->token)->patchJson((\$this->api)(\"{$path}/{\$made['id']}\"), ['{$title['column']}' => {$changed}, 'base_version' => \$made['version']])->assertStatus(409)->assertJsonPath('code', 'locked');"
            ."\n    ".$step('viewer', $approve, 'made').'->assertForbidden();';
        if ($sender === 'token') {
            $body .= "\n    ".$step('token', $approve, 'made')."->assertForbidden()->assertJsonPath('code', 'not_by_maker');";
        }
        if ($approval['reject'] !== null) {
            $body .= "\n    ".$step('checker', $approval['reject'], 'made')."->assertUnprocessable()->assertJsonValidationErrors(['note']);";
        }
        $body .= "\n    \$made = ".$step('checker', $approve, 'made', ", 'note' => 'Checked'")."->assertOk()->json('data');\n    expect(\$made['status'])->toBe('{$approval['approved']}');";
        if (in_array($approval['approved'], $approval['frozen'], true)) {
            $body .= "\n    \$this->asToken(\$this->token)->patchJson((\$this->api)(\"{$path}/{\$made['id']}\"), ['{$title['column']}' => {$changed}, 'base_version' => \$made['version']])->assertStatus(409)->assertJsonPath('code', 'locked');";
        }
        $body .= "\n    \$history = \$this->asToken(\$this->viewer)->getJson((\$this->api)(\"{$path}/{\$made['id']}/decisions\"))->assertOk()->json('data');"
            ."\n    expect(\$history)->toHaveCount(1)->and(\$history[0]['outcome'])->toBe('approved')->and(\$history[0]['note'])->toBe('Checked')->and(\$history[0]['decided_by_name'])->not->toBeNull();"
            ."\n    \$this->asToken(orgToken(createMember(\$this->w->c2), \$this->w->c2))->getJson((\$this->api)(\"{$path}/{\$made['id']}/decisions\", \$this->w->c2))->assertNotFound();";
        // Sent by the checker: the checker may not decide on it, another approver may.
        $body .= "\n\n    // The one who sent it may not decide on it.\n    ".$make('sent', 8)
            ."\n    \$sent = ".$step('checker', $send, 'sent')."->assertOk()->json('data');"
            ."\n    ".$step('checker', $approve, 'sent')."->assertForbidden()->assertJsonPath('code', 'not_by_submitter');";
        if ($approval['reject'] !== null) {
            $rejected = $workflow['transitions'][$approval['reject']]['to'];
            $body .= "\n    \$sent = ".$step('approver', $approval['reject'], 'sent', ", 'note' => 'Wrong amount'")."->assertOk()->json('data');\n    expect(\$sent['status'])->toBe('{$rejected}');"
                ."\n    expect(\$this->asToken(\$this->viewer)->getJson((\$this->api)(\"{$path}/{\$sent['id']}/decisions\"))->json('data.0'))->toMatchArray(['outcome' => 'rejected', 'note' => 'Wrong amount']);";
        } else {
            $body .= "\n    ".$step('approver', $approve, 'sent').'->assertOk();';
        }
        if ($approval['rule'] !== null) {
            $column = $approval['column'];
            $body .= "\n\n    // Within the limit (at or under it, same currency): approved when sent; above it, it waits."
                ."\n    trustedOrgRule(\$this->w->c1, '{$key}.{$approval['rule']}', ['amount' => {$payload}(\$this, '{$entity['name']}', 5)['{$column}'], 'currency' => \$made['currency']]);"
                ."\n    ".$make('small', 5)
                ."\n    \$small = ".$step($sender, $send, 'small')."->assertOk()->json('data');\n    expect(\$small['status'])->toBe('{$approval['approved']}');"
                ."\n    expect(\$this->asToken(\$this->viewer)->getJson((\$this->api)(\"{$path}/{\$small['id']}/decisions\"))->json('data.0.outcome'))->toBe('auto');"
                ."\n    ".$make('large', 6)
                ."\n    expect(".$step($sender, $send, 'large')."->assertOk()->json('data.status'))->toBe('{$waiting}');";
        }
        $label = $entity['plural']['en'];

        return <<<PHP

it('lets only a second person decide on {$label}, and keeps each decision', function () {{$body}
});

PHP;
    }

    /**
     * The shortest run of workflow steps from one state to another, or null when there is none.
     *
     * @param  array<string, mixed>  $workflow
     * @return list<string>|null
     */
    private function pathTo(array $workflow, string $from, string $to): ?array
    {
        $paths = [$from => []];
        $queue = [$from];
        while ($queue !== []) {
            $state = array_shift($queue);
            if ($state === $to) {
                return $paths[$state];
            }
            foreach ($workflow['transitions'] as $name => $transition) {
                if (in_array($state, $transition['from'], true) && ! isset($paths[$transition['to']])) {
                    $paths[$transition['to']] = [...$paths[$state], $name];
                    $queue[] = $transition['to'];
                }
            }
        }

        return null;
    }

    /** Steps of a run, each by someone allowed to take it (approving steps by the checker), the record kept fresh. */
    private function walk(array $entity, array $steps, string $record): string
    {
        $path = str_replace('_', '-', $entity['plural_name']);
        $body = '';
        foreach ($steps as $name) {
            $rule = $entity['blocks']['workflow']['transitions'][$name];
            $actor = $rule['permission'] === 'approve' || $rule['not_by_maker'] ? 'checker' : 'token';
            $body .= "\n    \${$record} = \$this->asToken(\$this->{$actor})->postJson((\$this->api)(\"{$path}/{\${$record}['id']}/steps/{$name}\"), ['base_version' => \${$record}['version']])->assertOk()->json('data');";
        }

        return $body;
    }

    /**
     * Posting: a record reaching the posting state is in the company's books once (op id), through
     * Accounting, kept as posted from then on, and posted back once by its step.
     *
     * @param  array<string, mixed>  $entity
     */
    private function ledgerTest(array $entity, string $payload): string
    {
        if (($ledger = $entity['blocks']['ledger_posting']) === null) {
            return '';
        }
        $key = $this->definition->key();
        $workflow = $entity['blocks']['workflow'];
        $toPost = $this->pathTo($workflow, $workflow['start'], $ledger['posts_at']);
        if ($toPost === null) {
            return '';
        }
        $path = str_replace('_', '-', $entity['plural_name']);
        $title = $entity['fields'][$entity['title']];
        $changed = $title['type'] === 'translatable' ? "['en' => 'Changed', 'bn' => 'বদল']" : "'Changed'";
        $journals = "Journal::inTenantOf(\$this->w->c1)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', \$this->w->c1->id)->where('source_module', '{$key}')->where('source_id', \$made['id'])";
        $body = "\n    \$made = \$this->asToken(\$this->token)->postJson((\$this->api)('{$path}'), {$payload}(\$this, '{$entity['name']}', 9))->assertCreated()->json('data');"
            ."\n    expect(\$made['journal_id'])->toBeNull();"
            .$this->walk($entity, $toPost, 'made')
            ."\n    expect(\$made['status'])->toBe('{$ledger['posts_at']}')->and(\$made['journal_id'])->not->toBeNull();"
            ."\n    \$journal = (clone {$journals})->first();"
            ."\n    expect(\$journal->getKey())->toBe(\$made['journal_id'])->and(\$journal->op_id)->toBe(\"{$key}-{$entity['name']}-{\$made['id']}-post\")"
            ."\n        ->and(\$journal->status->value)->toBe('posted')->and(\$journal->source_type)->toBe('{$entity['name']}');"
            ."\n    // Kept as posted: no change, no removal."
            ."\n    \$this->asToken(\$this->token)->patchJson((\$this->api)(\"{$path}/{\$made['id']}\"), ['{$title['column']}' => {$changed}, 'base_version' => \$made['version']])->assertStatus(409);"
            ."\n    \$this->asToken(\$this->token)->deleteJson((\$this->api)(\"{$path}/{\$made['id']}?base_version={\$made['version']}\"))->assertStatus(409);"
            ."\n    // Another company's books are never written: only this company's journal names the record."
            ."\n    expect(Journal::inTenantOf(\$this->w->c2)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', \$this->w->c2->id)->where('source_module', '{$key}')->count())->toBe(0);";
        if ($ledger['reverses_at'] !== null && ($back = $this->pathTo($workflow, $ledger['posts_at'], $ledger['reverses_at'])) !== null) {
            $body .= "\n\n    // Posted back once by its step."
                .$this->walk($entity, $back, 'made')
                ."\n    expect(\$made['reversal_journal_id'])->not->toBeNull()->not->toBe(\$made['journal_id'])"
                ."\n        ->and((clone {$journals})->count())->toBe(2);";
        }
        $label = $entity['plural']['en'];

        return <<<PHP

it('posts {$label} to the company\'s books once, through Accounting, and keeps them as posted', function () {{$body}
});

PHP;
    }

    /**
     * The portal record kind: found only in the unit and below (never another company, a branch
     * above it or a group), in the shown states, with only the listed details.
     *
     * @param  array<string, mixed>  $entity
     */
    private function portalTest(array $entity, string $payload): string
    {
        if (($portal = $entity['blocks']['portal']) === null) {
            return '';
        }
        $path = str_replace('_', '-', $entity['plural_name']);
        $workflow = $entity['blocks']['workflow'];
        $make = fn (string $record, int $n) => "\n    \${$record} = \$this->asToken(\$this->token)->postJson((\$this->api)('{$path}'), {$payload}(\$this, '{$entity['name']}', {$n}))->assertCreated()->json('data');";
        $body = "\n    \$portal = app({$entity['class']}Subjects::class);"
            ."\n    expect(app(\\App\\Platform\\Portal\\PortalSubjects::class)->has('{$portal['key']}'))->toBeTrue()->and(\$portal->relations())->toBe(".var_export($portal['relations'], true).');'
            .$make('made', 10);
        if ($portal['states'] !== null && ! in_array($workflow['start'], $portal['states'], true)) {
            $body .= "\n    // Not shown before it reaches a shown state.\n    expect(\$portal->find(\$this->w->c1, \$made['id']))->toBeNull();";
            $to = $this->pathTo($workflow, $workflow['start'], $portal['states'][0]);
            $body .= $this->walk($entity, $to ?? [], 'made');
        }
        $keys = [...($entity['blocks']['numbering'] !== null ? ['number'] : []), ...$portal['details'], ...($workflow !== null ? ['status'] : [])];
        $body .= "\n    \$subject = \$portal->find(\$this->w->c1, \$made['id']);"
            ."\n    expect(\$subject?->id)->toBe(\$made['id'])->and(\$subject->type)->toBe('{$portal['key']}')"
            ."\n        ->and(\$portal->find(\$this->w->c2, \$made['id']))->toBeNull()"
            ."\n        ->and(\$portal->find(\$this->w->b1, \$made['id']))->toBeNull()"
            ."\n        ->and(\$portal->search(\$this->w->g1, ''))->toBe([])"
            ."\n        ->and(\$portal->search(\$this->w->c2, ''))->toBe([])"
            ."\n        ->and(collect(\$portal->search(\$this->w->c1, ''))->pluck('id')->all())->toContain(\$made['id']);"
            ."\n    // Only the listed details, in both languages."
            ."\n    expect(array_keys(\$portal->details(\$subject, 'bn')))->toBe(".var_export($keys, true).')'
            ."\n        ->and(array_keys(\$portal->details(\$subject, 'en')))->toBe(".var_export($keys, true).');';
        $label = $entity['plural']['en'];

        return <<<PHP

it('shows {$label} in the portal only to their own unit and below, with only the listed details', function () {{$body}
});

PHP;
    }

    /**
     * The portal page (VB-2b): a linked person reads their own record and its child records in
     * the shown states with only the shown fields; another record, a staff member, another
     * company or partner get the same 404; the portal or the module off is 403.
     *
     * @param  array<string, mixed>  $entity
     */
    private function portalPageTest(array $entity, string $payload, string $member): string
    {
        $portal = $entity['blocks']['portal'];
        if ($portal === null || $portal['children'] === []) {
            return '';
        }
        $key = $this->definition->key();
        $slug = $this->definition->slug();
        $path = str_replace('_', '-', $entity['plural_name']);
        $workflow = $entity['blocks']['workflow'];
        $relation = $portal['relations'][0];
        $make = fn (string $record, int $n) => "\n    \${$record} = \$this->asToken(\$this->token)->postJson((\$this->api)('{$path}'), {$payload}(\$this, '{$entity['name']}', {$n}))->assertCreated()->json('data');";
        $body = "\n    // Two records of the kind: the person is linked to the first only.".$make('mine', 20).$make('theirs', 21);
        if ($portal['states'] !== null && ! in_array($workflow['start'], $portal['states'], true)) {
            $steps = $this->pathTo($workflow, $workflow['start'], $portal['states'][0]) ?? [];
            $body .= $this->walk($entity, $steps, 'mine').$this->walk($entity, $steps, 'theirs');
        }
        $entities = $this->definition->entities();
        $checks = '';
        foreach ($portal['children'] as $index => $child) {
            $kind = $entities[$child['entity']];
            $childPath = str_replace('_', '-', $kind['plural_name']);
            $via = $kind['fields'][$child['via']]['column'];
            $made = fn (string $record, string $parent, int $n) => "\n    \${$record} = \$this->asToken(\$this->token)->postJson((\$this->api)('{$childPath}'), [...{$payload}(\$this, '{$kind['name']}', {$n}), '{$via}' => \${$parent}['id']])->assertCreated()->json('data');";
            $shown = "shown{$index}";
            $body .= "\n    // {$kind['plural']['en']}: one of the person's record and one of the other record.".$made($shown, 'mine', 30 + $index * 3).$made("other{$index}", 'theirs', 31 + $index * 3);
            $hidden = '';
            $childFlow = $kind['blocks']['workflow'];
            if ($child['states'] !== null && ! in_array($childFlow['start'], $child['states'], true)) {
                $steps = $this->pathTo($childFlow, $childFlow['start'], $child['states'][0]) ?? [];
                $body .= $this->walk($kind, $steps, $shown).$this->walk($kind, $steps, "other{$index}");
                $body .= "\n    // One of the person's still in its first state: not shown.".$made("hidden{$index}", 'mine', 32 + $index * 3);
                $hidden = "->and(\$ids)->not->toContain(\$hidden{$index}['id'])";
            }
            $types = array_map(fn ($name) => $kind['fields'][$name]['type'], $child['details']);
            $keys = ['id', ...($kind['blocks']['numbering'] !== null ? ['number'] : []), ...($childFlow !== null ? ['status'] : []),
                ...array_map(fn ($name) => $kind['fields'][$name]['column'], $child['details']), ...(in_array('money', $types, true) ? ['currency'] : [])];
            $checks .= "\n    \$rows = \$this->asToken(\$person)->getJson(\"{\$portalApi}/{\$mine['id']}/{$childPath}\")->assertOk()->assertJsonPath('meta.total', 1)->json('data');"
                ."\n    \$ids = array_column(\$rows, 'id');"
                ."\n    expect(\$ids)->toBe([\${$shown}['id']])->and(\$ids)->not->toContain(\$other{$index}['id']){$hidden}"
                ."\n        // Only the fields the blueprint shows."
                ."\n        ->and(array_keys(\$rows[0]))->toBe(".var_export($keys, true).');'
                ."\n    \$this->asToken(\$person)->getJson(\"{\$portalApi}/{\$theirs['id']}/{$childPath}\")->assertNotFound();";
        }
        $children = var_export(array_map(fn ($child) => $child['entity'], $portal['children']), true);
        $label = $entity['plural']['en'];
        $modules = $this->modulesList();

        return <<<PHP

it('shows a person in the portal only their own {$label} and what belongs to them, read only', function () {{$body}
    \$portalApi = '/api/portal/{$slug}/{$path}';
    \$person = {$member}(\$this->w->c1, '{$portal['key']}', [\$mine['id']], '{$relation}');

    \$page = \$this->asToken(\$person)->getJson("{\$portalApi}/{\$mine['id']}")->assertOk()->json('data');
    expect(\$page['subject']['id'])->toBe(\$mine['id'])->and(\$page['children'])->toBe({$children});
    // The portal home opens this page.
    expect(\$this->asToken(\$person)->getJson('/api/portal')->assertOk()->json('data.records.0.page'))->toBe("/portal/{$slug}/{$path}/{\$mine['id']}");{$checks}

    // Another record, a staff member, another company and another partner: the same 404.
    \$this->asToken(\$person)->getJson("{\$portalApi}/{\$theirs['id']}")->assertNotFound();
    \$this->asToken(\$this->token)->getJson("{\$portalApi}/{\$mine['id']}")->assertNotFound();
    \$this->asToken({$member}(\$this->w->c2, '{$portal['key']}', [\$mine['id']], '{$relation}'))->getJson("{\$portalApi}/{\$mine['id']}")->assertNotFound();
    setPlan(\$this->w->g3, 'business');
    foreach ([{$modules}] as \$module) {
        toggles()->enable(\$this->w->g3, \$module, 'Test setup');
    }
    \$this->asToken({$member}(\$this->w->c4, '{$portal['key']}', [\$mine['id']], '{$relation}'))->getJson("{\$portalApi}/{\$mine['id']}")->assertNotFound();
    // The staff API stays closed to portal members.
    \$this->asToken(\$person)->getJson((\$this->api)('{$path}'))->assertForbidden();

    // The portal or the module off: refused.
    toggles()->disable(\$this->w->c1, 'client_portal', 'Test');
    \$this->asToken(\$person)->getJson("{\$portalApi}/{\$mine['id']}")->assertForbidden();
    toggles()->inherit(\$this->w->c1, 'client_portal', 'Test');
    toggles()->disable(\$this->w->c1, '{$key}', 'Test');
    \$this->asToken(\$person)->getJson("{\$portalApi}/{\$mine['id']}")->assertForbidden();
});

PHP;
    }

    /** The modules a test switches on: the required ones, the client portal for portal pages, the module. */
    private function modulesList(): string
    {
        $pages = array_filter($this->definition->entities(), fn ($entity) => ($entity['blocks']['portal']['children'] ?? []) !== []) !== [];

        return implode(', ', array_map(fn ($module) => "'{$module}'", [...$this->definition->data['requires'], ...($pages ? ['client_portal'] : []), $this->definition->key()]));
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
