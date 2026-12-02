<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Studio\Models\StudioAppKey;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Models\Partner;
use Modules\NoCode\Models\Install;
use Modules\NoCode\Models\Record;
use Modules\NoCode\Models\Value;

/*
 * VB-5b: a published app's records, run from its blueprint (no code): made
 * once per op_id, listed with search and filters, changed with their
 * version, numbered by the prefix rule, unique values guarded, links to the
 * same company only, removed unless linked; the app's own permissions, the
 * app off, the module off, another company and another partner.
 */

function toolBlueprint(): array
{
    $label = fn (string $en, string $bn) => ['en' => $en, 'bn' => $bn];

    return [
        'key' => 'tool_desk', 'name' => $label('Tool desk', 'যন্ত্র ডেস্ক'), 'description' => $label('Machines and repairs', 'যন্ত্র ও মেরামত'),
        'icon' => 'package', 'requires' => [],
        'entities' => [
            'machine' => [
                'label' => $label('Machine', 'যন্ত্র'), 'plural' => $label('Machines', 'যন্ত্র'),
                'search' => ['name'], 'filters' => ['kind', 'in_use'], 'columns' => ['name', 'kind', 'cost'],
                'fields' => [
                    'name' => ['type' => 'text', 'required' => true, 'unique' => true, 'label' => $label('Name', 'নাম')],
                    'kind' => ['type' => 'enum', 'required' => true, 'label' => $label('Kind', 'ধরন'), 'options' => ['lathe' => $label('Lathe', 'লেদ'), 'drill' => $label('Drill', 'ড্রিল')]],
                    'cost' => ['type' => 'money', 'label' => $label('Cost', 'দাম')],
                    'bought_on' => ['type' => 'date', 'label' => $label('Bought on', 'কেনা হয়েছে')],
                    'in_use' => ['type' => 'boolean', 'label' => $label('In use', 'চালু')],
                    'nickname' => ['type' => 'translatable', 'label' => $label('Nickname', 'ডাকনাম')],
                ],
                'blocks' => ['numbering' => ['prefix' => 'MAC']],
            ],
            'repair' => [
                'label' => $label('Repair', 'মেরামত'), 'plural' => $label('Repairs', 'মেরামত'),
                'title' => 'summary', 'search' => ['summary'], 'filters' => ['machine_id'],
                'fields' => [
                    'summary' => ['type' => 'text', 'required' => true, 'label' => $label('Summary', 'সারাংশ')],
                    'machine_id' => ['type' => 'belongs_to', 'entity' => 'machine', 'required' => true, 'label' => $label('Machine', 'যন্ত্র')],
                    'hours' => ['type' => 'quantity', 'label' => $label('Hours', 'ঘণ্টা')],
                    'notes' => ['type' => 'long_text', 'label' => $label('Notes', 'নোট')],
                ],
            ],
        ],
    ];
}

beforeEach(function () {
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    $house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    expect(app(ModuleGenerator::class)->problems(toolBlueprint(), false))->toBe([]);
    $publication = StudioPublication::query()->forceCreate([
        'partner_id' => $house->id, 'key' => 'tool_desk', 'version' => 1, 'name' => toolBlueprint()['name'], 'blueprint' => toolBlueprint(),
        'sha256' => str_repeat('b', 64), 'status' => StudioPublication::APPROVED, 'submitted_by' => (string) str()->ulid(),
    ]);
    app(RuntimeApps::class)->registerPermissions(app(RuntimeApps::class)->definition($publication));
    RuntimeApps::refresh();

    foreach ([$this->w->g1, $this->w->g3] as $group) {
        setPlan($group, 'business');
        toggles()->enable($group, 'nocode', 'Test setup');
    }
    $this->owner = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs", ['key' => 'tool_desk'])->assertCreated();
    $this->viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['tool_desk.view'], 'Viewer')), $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/nocode/apps/tool_desk/{$path}";
    $this->machine = fn (array $data = []) => $this->asToken($this->owner)->postJson(($this->api)('machines'), ['name' => 'Big Lathe', 'kind' => 'lathe', 'cost_minor' => 150000, 'in_use' => true, ...$data]);
});

it('makes, lists, reads, changes and removes records, numbered and audited', function () {
    $made = ($this->machine)(['op_id' => 'tap-1', 'nickname' => ['en' => 'Old one', 'bn' => 'পুরনো']])->assertCreated()->json('data');
    expect($made)->toMatchArray(['name' => 'Big Lathe', 'kind' => 'lathe', 'cost_minor' => 150000, 'currency' => 'BDT', 'version' => 1, 'app_version' => 1])
        ->and($made['number'])->toBe('MAC-'.now()->format('Y').'-00001');
    ($this->machine)(['op_id' => 'tap-1'])->assertOk()->assertJsonPath('data.id', $made['id']);
    $second = $this->asToken($this->owner)->postJson(($this->api)('machines'), ['name' => 'Small drill', 'kind' => 'drill', 'cost_minor' => 9900, 'in_use' => false])
        ->assertCreated()->assertJsonPath('data.cost_minor', 9900)->json('data');
    expect($second['number'])->toEndWith('-00002');

    // Search (any case) and filters read the index, never the JSON.
    $found = $this->asToken($this->viewer)->getJson(($this->api)('machines?q=LATHE'))->assertOk()->json('data');
    expect(collect($found)->pluck('id')->all())->toBe([$made['id']]);
    expect(collect($this->asToken($this->viewer)->getJson(($this->api)('machines?kind=drill'))->json('data'))->pluck('id')->all())->toBe([$second['id']]);
    expect(collect($this->asToken($this->viewer)->getJson(($this->api)('machines?in_use=0'))->json('data'))->pluck('id')->all())->toBe([$second['id']]);
    $this->asToken($this->viewer)->getJson(($this->api)('machines?kind=saw'))->assertUnprocessable();
    $this->asToken($this->viewer)->getJson(($this->api)("machines/{$made['id']}"))->assertOk()->assertJsonPath('data.nickname.bn', 'পুরনো');

    $changed = $this->asToken($this->owner)->patchJson(($this->api)("machines/{$made['id']}"), ['name' => 'Big lathe 2', 'base_version' => 1])->assertOk()->json('data');
    expect($changed)->toMatchArray(['name' => 'Big lathe 2', 'kind' => 'lathe', 'version' => 2, 'title' => 'Big lathe 2']);
    $this->asToken($this->owner)->patchJson(($this->api)("machines/{$made['id']}"), ['name' => 'Again', 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

    // A repair links to it: it stays until the repair goes.
    $repair = $this->asToken($this->owner)->postJson(($this->api)('repairs'), ['summary' => 'Belt', 'machine_id' => $made['id'], 'hours_milli' => 2500, 'notes' => 'Long text'])
        ->assertCreated()->assertJsonPath('data.hours_milli', 2500)->json('data');
    $this->asToken($this->owner)->deleteJson(($this->api)("machines/{$made['id']}?base_version=2"))->assertStatus(409)->assertJsonPath('code', 'in_use');
    $this->asToken($this->owner)->deleteJson(($this->api)("repairs/{$repair['id']}?base_version=1"))->assertNoContent();
    $this->asToken($this->owner)->deleteJson(($this->api)("machines/{$made['id']}?base_version=2"))->assertNoContent();
    expect(Value::inTenantOf($this->w->c1)->where('record_id', $made['id'])->exists())->toBeFalse();

    $actions = AuditLog::query()->where('organization_id', $this->w->c1->id)->where('action', 'like', 'tool_desk.%')->pluck('action')->all();
    expect($actions)->toContain('tool_desk.machine_created', 'tool_desk.machine_updated', 'tool_desk.machine_deleted', 'tool_desk.repair_created');
});

it('checks every field against the published blueprint', function () {
    ($this->machine)()->assertCreated();
    // Unknown fields are refused, never kept.
    ($this->machine)(['name' => 'Other', 'colour' => 'red', 'organization_id' => $this->w->c2->id])->assertUnprocessable()->assertJsonValidationErrors(['colour', 'organization_id']);
    ($this->machine)(['name' => 'Other', 'kind' => 'saw'])->assertUnprocessable()->assertJsonValidationErrors('kind');
    ($this->machine)(['name' => 'Other', 'cost_minor' => -5])->assertUnprocessable()->assertJsonValidationErrors('cost_minor');
    ($this->machine)(['name' => 'Other', 'bought_on' => '2026-13-40'])->assertUnprocessable()->assertJsonValidationErrors('bought_on');
    $this->asToken($this->owner)->postJson(($this->api)('machines'), ['kind' => 'lathe'])->assertUnprocessable()->assertJsonValidationErrors('name');
    // Unique, whatever the case.
    ($this->machine)(['name' => 'BIG LATHE'])->assertUnprocessable()->assertJsonValidationErrors('name');

    // A link must be a record of the same app and company.
    $this->asToken($this->owner)->postJson(($this->api)('repairs'), ['summary' => 'X', 'machine_id' => (string) str()->ulid()])->assertUnprocessable()->assertJsonValidationErrors('machine_id');
    $c2 = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($c2)->postJson("/api/organizations/{$this->w->c2->id}/nocode/installs", ['key' => 'tool_desk'])->assertCreated();
    $theirs = $this->asToken($c2)->postJson(($this->api)('machines', $this->w->c2), ['name' => 'Theirs', 'kind' => 'lathe'])->assertCreated()->json('data');
    $this->asToken($this->owner)->postJson(($this->api)('repairs'), ['summary' => 'X', 'machine_id' => $theirs['id']])->assertUnprocessable()->assertJsonValidationErrors('machine_id');
    // Each company has its own unique values and numbers.
    expect($theirs['number'])->toEndWith('-00001');
});

it('numbers with the prefix rule of the unit', function () {
    trustedOrgRule($this->w->c1, RuntimeApps::ruleKey('tool_desk', 'machine_number_prefix'), 'TD');
    expect(($this->machine)()->assertCreated()->json('data.number'))->toStartWith('TD-');
    $setup = $this->asToken($this->viewer)->getJson(($this->api)('setup'))->assertOk()->assertJsonPath('data.can.manage', false)->json('data');
    expect(collect($setup['schema']['entities'])->pluck('path')->all())->toBe(['machines', 'repairs'])
        ->and($setup['options']['machine'])->toHaveCount(1);
});

it('needs the app\'s permissions, the app on and the module on', function () {
    $made = ($this->machine)()->assertCreated()->json('data');
    $this->asToken($this->viewer)->postJson(($this->api)('machines'), ['name' => 'X', 'kind' => 'lathe'])->assertForbidden();
    $this->asToken($this->viewer)->patchJson(($this->api)("machines/{$made['id']}"), ['name' => 'X', 'base_version' => 1])->assertForbidden();
    $this->asToken($this->viewer)->deleteJson(($this->api)("machines/{$made['id']}?base_version=1"))->assertForbidden();
    $nobody = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['nocode.view'], 'Apps only')), $this->w->c1);
    $this->asToken($nobody)->getJson(($this->api)('machines'))->assertForbidden();
    $this->asToken($this->owner)->getJson('/api/organizations/'.$this->w->c1->id.'/nocode/apps/tool_desk/pumps')->assertNotFound()->assertJsonPath('code', 'unknown_entity');
    $this->asToken($this->owner)->getJson('/api/organizations/'.$this->w->c1->id.'/nocode/apps/other_app/setup')->assertNotFound()->assertJsonPath('code', 'not_installed');

    // The app off: 403, the records kept.
    $install = $this->asToken($this->owner)->getJson("/api/organizations/{$this->w->c1->id}/nocode/apps")->json('data.apps.0.install');
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs/{$install['id']}/switch", ['on' => false, 'base_version' => $install['version']])->assertOk();
    $this->asToken($this->owner)->getJson(($this->api)('machines'))->assertForbidden()->assertJsonPath('code', 'app_off');
    expect(Record::inTenantOf($this->w->c1)->whereKey($made['id'])->exists())->toBeTrue();
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs/{$install['id']}/switch", ['on' => true, 'base_version' => $install['version'] + 1])->assertOk();

    // The module off at the group: 403, the records kept.
    toggles()->disable($this->w->g1, 'nocode', 'Stop no-code apps');
    $this->asToken($this->owner)->getJson(($this->api)('machines'))->assertForbidden();
    expect(Record::inTenantOf($this->w->c1)->whereKey($made['id'])->exists())->toBeTrue();
});

it('keeps each unit, company and partner to its own records', function () {
    $atCompany = ($this->machine)()->assertCreated()->json('data');
    $branch = orgToken(staffWithRoles($this->w->b1, makeRole($this->w->b1, ['tool_desk.view', 'tool_desk.manage'], 'Branch')), $this->w->b1);
    $atBranch = $this->asToken($branch)->postJson(($this->api)('machines', $this->w->b1), ['name' => 'Branch drill', 'kind' => 'drill'])->assertCreated()->json('data');
    // The company sees its branches' records; a branch only its own and below.
    expect(collect($this->asToken($this->owner)->getJson(($this->api)('machines'))->json('data'))->pluck('id')->all())->toContain($atCompany['id'], $atBranch['id']);
    expect(collect($this->asToken($branch)->getJson(($this->api)('machines', $this->w->b1))->json('data'))->pluck('id')->all())->toBe([$atBranch['id']]);
    $this->asToken($branch)->getJson(($this->api)("machines/{$atCompany['id']}", $this->w->b1))->assertNotFound();

    // Another company of the group, with the app: never C1's records.
    $c2 = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($c2)->postJson("/api/organizations/{$this->w->c2->id}/nocode/installs", ['key' => 'tool_desk'])->assertCreated();
    $this->asToken($c2)->getJson(($this->api)("machines/{$atCompany['id']}", $this->w->c2))->assertNotFound();
    $this->asToken($c2)->patchJson(($this->api)("machines/{$atCompany['id']}", $this->w->c2), ['name' => 'Mine', 'base_version' => 1])->assertNotFound();
    expect($this->asToken($c2)->getJson(($this->api)('machines', $this->w->c2))->json('data'))->toBe([]);
    $this->asToken($c2)->getJson(($this->api)('machines'))->assertNotFound();

    // Another partner's company does not reach C1.
    $c4 = orgToken(createMember($this->w->c4), $this->w->c4);
    $this->asToken($c4)->getJson(($this->api)('machines'))->assertNotFound();
    $this->asToken($c4)->getJson(($this->api)('machines', $this->w->c4))->assertNotFound()->assertJsonPath('code', 'not_installed');
});

it('puts each installed app in the menu for people who may view it, with its screen texts in setup', function () {
    $entry = fn (string $token) => collect($this->asToken($token)->getJson('/api/menu')->assertOk()->json('data'))->firstWhere('key', 'app_tool_desk');

    expect($entry($this->viewer))->toMatchArray(['module' => 'nocode', 'label' => 'Tool desk', 'route' => '/no-code/tool_desk/machines', 'section' => 'business'])
        ->and(collect($entry($this->viewer)['children'])->pluck('route')->all())->toBe(['/no-code/tool_desk/machines', '/no-code/tool_desk/repairs']);
    $nobody = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['nocode.view'], 'Apps only')), $this->w->c1);
    expect($entry($nobody))->toBeNull();

    $texts = $this->asToken($this->viewer)->getJson(($this->api)('setup'))->assertOk()->json('data.texts');
    expect($texts['en']['entities']['machine']['plural'])->toBe('Machines')
        ->and($texts['bn']['entities']['machine']['plural'])->toBe('যন্ত্র')
        ->and($texts['en']['fields']['machine']['number'])->not->toBeEmpty();

    // Another company of the group (not installed) and another partner's company: no entry.
    expect($entry(orgToken(createMember($this->w->c2), $this->w->c2)))->toBeNull()
        ->and($entry(orgToken(createMember($this->w->c4), $this->w->c4)))->toBeNull();

    // The app off, then the module off: gone from the menu.
    $install = $this->asToken($this->owner)->getJson("/api/organizations/{$this->w->c1->id}/nocode/apps")->json('data.apps.0.install');
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs/{$install['id']}/switch", ['on' => false, 'base_version' => $install['version']])->assertOk();
    expect($entry($this->viewer))->toBeNull();
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs/{$install['id']}/switch", ['on' => true, 'base_version' => $install['version'] + 1])->assertOk();
    expect($entry($this->viewer))->not->toBeNull();
    toggles()->disable($this->w->g1, 'nocode', 'Stop no-code apps');
    expect($entry($this->viewer))->toBeNull();
});

it('is read-only once the app is promoted to a code module (VB-6d)', function () {
    $made = ($this->machine)()->assertCreated()->json('data');
    StudioAppKey::query()->forceCreate([
        'key' => 'tool_desk', 'partner_id' => Partner::query()->where('is_house', true)->value('id'),
        'promoted_version' => 1, 'promoted_at' => now(),
    ]);

    $setup = $this->asToken($this->owner)->getJson(($this->api)('setup'))->assertOk()->json('data');
    expect($setup['promoted'])->toBeTrue()->and($setup['can']['manage'])->toBeFalse();
    // Reading goes on.
    $this->asToken($this->viewer)->getJson(($this->api)('machines'))->assertOk()->assertJsonCount(1, 'data');
    $this->asToken($this->viewer)->getJson(($this->api)("machines/{$made['id']}"))->assertOk();
    // Nothing changes until the records are moved.
    ($this->machine)(['name' => 'Another'])->assertStatus(409)->assertJsonPath('code', 'promoted');
    $this->asToken($this->owner)->patchJson(($this->api)("machines/{$made['id']}"), ['name' => 'Renamed', 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'promoted');
    $this->asToken($this->owner)->deleteJson(($this->api)("machines/{$made['id']}?base_version=1"))->assertStatus(409)->assertJsonPath('code', 'promoted');
    expect(Record::inTenantOf($this->w->c1)->whereKey($made['id'])->value('version'))->toBe(1);

    // No upgrade, and no new company installs it.
    $install = Install::inTenantOf($this->w->c1)->where('app_key', 'tool_desk')->first();
    $this->asToken($this->owner)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs/{$install->id}/upgrade", ['base_version' => $install->version])
        ->assertStatus(409)->assertJsonPath('code', 'promoted');
    $other = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($other)->postJson("/api/organizations/{$this->w->c2->id}/nocode/installs", ['key' => 'tool_desk'])->assertNotFound()->assertJsonPath('code', 'app_not_offered');
});
