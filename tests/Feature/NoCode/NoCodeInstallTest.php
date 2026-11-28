<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\Event;
use Modules\NoCode\Events\AppInstalled;
use Modules\NoCode\Events\AppUpgraded;
use Modules\NoCode\Models\Install;

/*
 * VB-5a: a company installs an approved no-code app at its newest version,
 * upgrades only on purpose, switches it off (records kept) and on again.
 * The permission, the module off, the modules the app needs, another
 * company and another partner's company.
 */

beforeEach(function () {
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    setPlan($this->w->g1, 'business');
    toggles()->enable($this->w->g1, 'nocode', 'Test setup');
    $this->owner = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->viewer = orgToken(staffWithRoles($this->w->c1, makeRole($this->w->c1, ['nocode.view'], 'Viewer')), $this->w->c1);
    $this->api = fn (string $path, $unit = null) => '/api/organizations/'.($unit ?? $this->w->c1)->id."/nocode/{$path}";
    $this->publish = function (string $key, int $version, string $status = StudioPublication::APPROVED, array $requires = []) {
        $blueprint = json_decode((string) file_get_contents(base_path('docs/blueprints/service-desk.json')), true);
        $blueprint['key'] = $key;
        $blueprint['requires'] = $requires;

        return StudioPublication::query()->forceCreate([
            'partner_id' => $this->house->id, 'key' => $key, 'version' => $version, 'name' => $blueprint['name'],
            'blueprint' => $blueprint, 'sha256' => str_repeat('a', 64), 'status' => $status, 'submitted_by' => (string) str()->ulid(),
        ]);
    };
});

it('installs the newest approved version, upgrades on purpose, and switches off keeping the install', function () {
    Event::fake([AppInstalled::class, AppUpgraded::class]);
    ($this->publish)('tool_desk', 1);
    ($this->publish)('tool_desk', 2, StudioPublication::PENDING);

    $list = $this->asToken($this->viewer)->getJson(($this->api)('apps'))->assertOk()->assertJsonPath('data.can_manage', false)->json('data.apps');
    expect($list)->toHaveCount(1)->and($list[0])->toMatchArray(['key' => 'tool_desk', 'version' => 1, 'install' => null]);

    $this->asToken($this->viewer)->postJson(($this->api)('installs'), ['key' => 'tool_desk'])->assertForbidden();
    $this->asToken($this->owner)->postJson(($this->api)('installs'), ['key' => 'tool_desk', 'organization_id' => $this->w->c2->id])->assertUnprocessable();
    $this->asToken($this->owner)->postJson(($this->api)('installs'), ['key' => 'nothing_here'])->assertNotFound()->assertJsonPath('code', 'app_not_offered');
    $install = $this->asToken($this->owner)->postJson(($this->api)('installs'), ['key' => 'tool_desk'])->assertCreated()
        ->assertJsonPath('data.app_version', 1)->assertJsonPath('data.is_active', true)->json('data');
    $this->asToken($this->owner)->postJson(($this->api)('installs'), ['key' => 'tool_desk'])->assertStatus(409)->assertJsonPath('code', 'already_installed');
    Event::assertDispatched(AppInstalled::class, fn ($event) => $event->companyId === $this->w->c1->id && $event->appVersion === 1);

    // Pending versions are not taken; an approved newer one only by an upgrade.
    $this->asToken($this->owner)->postJson(($this->api)("installs/{$install['id']}/upgrade"), ['base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'up_to_date');
    StudioPublication::query()->where('key', 'tool_desk')->where('version', 2)->update(['status' => StudioPublication::APPROVED]);
    $this->asToken($this->owner)->getJson(($this->api)('apps'))->assertOk()->assertJsonPath('data.apps.0.install.upgrade_to', 2);
    $this->asToken($this->owner)->postJson(($this->api)("installs/{$install['id']}/upgrade"), ['base_version' => 5])->assertStatus(409)->assertJsonPath('code', 'changed_meanwhile');
    $this->asToken($this->owner)->postJson(($this->api)("installs/{$install['id']}/upgrade"), ['base_version' => 1])->assertOk()
        ->assertJsonPath('data.app_version', 2)->assertJsonPath('data.version', 2);
    Event::assertDispatched(AppUpgraded::class, fn ($event) => $event->fromVersion === 1 && $event->toVersion === 2);

    $this->asToken($this->owner)->postJson(($this->api)("installs/{$install['id']}/switch"), ['on' => false, 'base_version' => 2])->assertOk()->assertJsonPath('data.is_active', false);
    expect(Install::inTenantOf($this->w->c1)->whereKey($install['id'])->exists())->toBeTrue();
    // Retired: offered to nobody, still listed where installed.
    StudioPublication::query()->where('key', 'tool_desk')->update(['status' => StudioPublication::RETIRED]);
    $this->asToken($this->owner)->getJson(($this->api)('apps'))->assertOk()->assertJsonPath('data.apps.0.offered', false)->assertJsonPath('data.apps.0.install.upgrade_to', null);
    $this->asToken($this->owner)->postJson(($this->api)("installs/{$install['id']}/switch"), ['on' => true, 'base_version' => 3])->assertOk()->assertJsonPath('data.is_active', true);

    $actions = AuditLog::query()->where('organization_id', $this->w->c1->id)->where('action', 'like', 'nocode.%')->pluck('action')->all();
    expect($actions)->toContain('nocode.app_installed', 'nocode.app_upgraded', 'nocode.app_switched_off', 'nocode.app_switched_on');
});

it('needs the modules the app needs, on for the company', function () {
    ($this->publish)('tool_desk', 1, StudioPublication::APPROVED, ['fleet']);
    $this->asToken($this->owner)->getJson(($this->api)('apps'))->assertOk()->assertJsonPath('data.apps.0.missing_modules', ['fleet']);
    $this->asToken($this->owner)->postJson(($this->api)('installs'), ['key' => 'tool_desk'])->assertUnprocessable()->assertJsonPath('code', 'needs_modules');
    toggles()->enable($this->w->g1, 'hrm', 'Test setup');
    toggles()->enable($this->w->g1, 'fleet', 'Test setup');
    $this->asToken($this->owner)->postJson(($this->api)('installs'), ['key' => 'tool_desk'])->assertCreated();
});

it('is refused with the module off, at a group, and for another company or partner', function () {
    ($this->publish)('tool_desk', 1);
    $install = $this->asToken($this->owner)->postJson(($this->api)('installs'), ['key' => 'tool_desk'])->assertCreated()->json('data');

    // A branch works for its company; a group has no apps of its own.
    $this->asToken($this->owner)->getJson(($this->api)('apps', $this->w->b1))->assertOk()->assertJsonPath('data.apps.0.install.id', $install['id']);
    $groupOwner = orgToken(createMember($this->w->g1), $this->w->g1);
    $this->asToken($groupOwner)->getJson(($this->api)('apps', $this->w->g1))->assertUnprocessable()->assertJsonPath('code', 'not_company');

    // Another company of the same group: its own list, never C1's install.
    $c2 = orgToken(createMember($this->w->c2), $this->w->c2);
    $this->asToken($c2)->getJson(($this->api)('apps', $this->w->c2))->assertOk()->assertJsonPath('data.apps.0.install', null);
    $this->asToken($c2)->postJson(($this->api)("installs/{$install['id']}/switch", $this->w->c2), ['on' => false, 'base_version' => 1])->assertNotFound();
    $this->asToken($c2)->getJson(($this->api)('apps'))->assertNotFound();

    // Another partner's company does not reach C1.
    $c4 = orgToken(createMember($this->w->c4), $this->w->c4);
    $this->asToken($c4)->getJson(($this->api)('apps'))->assertNotFound();

    // Module off at the group: 403, the install kept.
    toggles()->disable($this->w->g1, 'nocode', 'Stop no-code apps');
    $this->asToken($this->owner)->getJson(($this->api)('apps'))->assertForbidden();
    expect(Install::inTenantOf($this->w->c1)->whereKey($install['id'])->exists())->toBeTrue();
});
