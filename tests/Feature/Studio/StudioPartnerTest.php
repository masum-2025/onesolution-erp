<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Studio\Models\StudioAppKey;
use App\Platform\Studio\Services\PublishedApps;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Partner;

/*
 * VB-6c: the Studio for partners whose agreement has it. A partner's owners
 * make and publish no-code apps for their own clients (maker-checker inside
 * the partner, the house as the backstop); no code, no module read back,
 * no AI. Keys are the partner's platform-wide. Another partner's clients
 * never see, install, grant or set anything of its apps.
 */

beforeEach(function () {
    config(['tenancy.throttle.sensitive' => 1000]);
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $this->houseOwner = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Owner), $this->house);
    $this->maker = partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Owner), $this->w->partnerA);
    $this->checker = partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Owner), $this->w->partnerA);
    $this->enable = fn (Partner $partner, string $action = 'enable') => $this->artisan('partners:studio', ['action' => $action, 'partner' => $partner->slug, '--reason' => 'Agreement says so'])->assertSuccessful();
    $this->send = function (string $token, string $key) {
        $blueprint = json_decode((string) file_get_contents(base_path('docs/blueprints/service-desk.json')), true);
        $blueprint['key'] = $key;
        $draft = $this->asToken($token)->postJson('/api/partner/studio/blueprints', ['blueprint' => $blueprint])->assertCreated()->json('data');

        return $this->asToken($token)->postJson("/api/partner/studio/blueprints/{$draft['id']}/publish", ['base_version' => $draft['version'], 'note' => 'First']);
    };
    foreach ([$this->w->g1, $this->w->g3] as $group) {
        setPlan($group, 'business');
        toggles()->enable($group, 'nocode', 'Test setup');
    }
});

it('keeps the Studio closed until the platform turns it on for the partner, audited', function () {
    $this->asToken($this->maker)->getJson('/api/partner/studio/catalogue')->assertForbidden()->assertJsonPath('code', 'studio_off');

    $this->artisan('partners:studio', ['action' => 'enable', 'partner' => $this->w->partnerA->slug])->assertFailed();
    $this->artisan('partners:studio', ['action' => 'enable', 'partner' => $this->house->slug, '--reason' => 'Agreement says so'])->assertFailed();
    $this->artisan('partners:studio', ['action' => 'open', 'partner' => $this->w->partnerA->slug, '--reason' => 'Agreement says so'])->assertFailed();
    ($this->enable)($this->w->partnerA);
    expect(AuditLog::query()->where('action', 'studio.partner_enabled')->where('partner_id', $this->w->partnerA->id)->value('reason'))->toBe('Agreement says so');

    $this->asToken($this->maker)->getJson('/api/partner/studio/catalogue')->assertOk()
        ->assertJsonPath('data.can_generate', false)->assertJsonPath('data.is_house', false);
    $this->asToken($this->maker)->getJson('/api/partner/studio/templates')->assertOk();
    // The house's own tools stay the house's.
    $this->asToken($this->maker)->postJson('/api/partner/studio/blueprints/ai', ['description' => 'A register of visitors at the gate, with their phone and host.'])
        ->assertForbidden()->assertJsonPath('code', 'not_house');
    $this->asToken($this->maker)->postJson('/api/partner/studio/blueprints', ['from_module' => 'fleet'])->assertForbidden()->assertJsonPath('code', 'not_house');
    $draft = $this->asToken($this->maker)->postJson('/api/partner/studio/blueprints', ['from_template' => 'visitor-log'])->assertCreated()->json('data');
    $this->asToken($this->maker)->postJson("/api/partner/studio/blueprints/{$draft['id']}/generate")->assertForbidden()->assertJsonPath('code', 'not_house');
    // Its drafts are its own: the house does not see them, it does not see the house's.
    expect(collect($this->asToken($this->houseOwner)->getJson('/api/partner/studio/blueprints')->json('data'))->pluck('id')->all())->not->toContain($draft['id']);
    $this->asToken($this->houseOwner)->getJson("/api/partner/studio/blueprints/{$draft['id']}")->assertNotFound();
    // Support staff of the partner are not owners.
    $support = partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Support), $this->w->partnerA);
    $this->asToken($support)->getJson('/api/partner/studio/blueprints')->assertForbidden();

    ($this->enable)($this->w->partnerA, 'disable');
    $this->asToken($this->maker)->getJson('/api/partner/studio/blueprints')->assertForbidden()->assertJsonPath('code', 'studio_off');
    expect(AuditLog::query()->where('action', 'studio.partner_disabled')->exists())->toBeTrue();
});

it('lets a partner publish for its own clients only, approved by its second owner', function () {
    ($this->enable)($this->w->partnerA);
    ($this->enable)($this->w->partnerB);
    $sent = ($this->send)($this->maker, 'a_desk')->assertCreated()->json('data');
    $this->asToken($this->maker)->postJson("/api/partner/studio/publications/{$sent['id']}/approve")->assertForbidden()->assertJsonPath('code', 'own_publication');
    // Another partner neither sees nor decides it.
    $other = partnerToken(createPartnerStaff($this->w->partnerB, PartnerUserRole::Owner), $this->w->partnerB);
    expect($this->asToken($other)->getJson('/api/partner/studio/publications')->assertOk()->json('data'))->toBe([]);
    $this->asToken($other)->postJson("/api/partner/studio/publications/{$sent['id']}/approve")->assertNotFound()->assertJsonPath('code', 'publication_not_found');
    $this->asToken($other)->getJson('/api/partner/studio/publications?scope=partners')->assertForbidden()->assertJsonPath('code', 'not_house');
    $this->asToken($this->checker)->postJson("/api/partner/studio/publications/{$sent['id']}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

    // Its clients get it; another partner's clients never do.
    expect(app(PublishedApps::class)->offered($this->w->partnerA->id)->pluck('key')->all())->toBe(['a_desk'])
        ->and(app(PublishedApps::class)->offered($this->w->partnerB->id))->toHaveCount(0)
        ->and(app(PublishedApps::class)->offered(null))->toHaveCount(0);
    $c1 = orgToken(createMember($this->w->c1), $this->w->c1);
    $c4 = orgToken(createMember($this->w->c4), $this->w->c4);
    expect(collect($this->asToken($c1)->getJson("/api/organizations/{$this->w->c1->id}/nocode/apps")->assertOk()->json('data.apps'))->pluck('key')->all())->toBe(['a_desk'])
        ->and($this->asToken($c4)->getJson("/api/organizations/{$this->w->c4->id}/nocode/apps")->assertOk()->json('data.apps'))->toBe([]);
    $this->asToken($c4)->postJson("/api/organizations/{$this->w->c4->id}/nocode/installs", ['key' => 'a_desk'])->assertNotFound()->assertJsonPath('code', 'app_not_offered');
    $this->asToken($c1)->postJson("/api/organizations/{$this->w->c1->id}/nocode/installs", ['key' => 'a_desk'])->assertCreated();

    // Role permissions and rules: named for its clients only; never granted elsewhere.
    $permissions = fn (string $token, $org) => collect($this->asToken($token)->getJson("/api/organizations/{$org->id}/permissions")->assertOk()->json('data'))->pluck('permissions')->flatten(1)->pluck('key')->all();
    expect($permissions($c1, $this->w->c1))->toContain('a_desk.view')
        ->and($permissions($c4, $this->w->c4))->not->toContain('a_desk.view');
    $this->asToken($c4)->postJson("/api/organizations/{$this->w->c4->id}/roles", ['name' => ['en' => 'Desk'], 'permissions' => ['a_desk.view']])
        ->assertForbidden()->assertJsonPath('code', 'cannot_grant');
    $rules = fn (string $token, $org) => json_encode($this->asToken($token)->getJson("/api/organizations/{$org->id}/rules")->assertOk()->json('data'));
    expect($rules($c1, $this->w->c1))->toContain('nocode.a_desk.')
        ->and($rules($c4, $this->w->c4))->not->toContain('nocode.a_desk.');
    $this->asToken($c4)->getJson("/api/organizations/{$this->w->c4->id}/rules/nocode.a_desk.service_request_number_prefix")->assertNotFound();
    expect(json_encode($this->asToken($other)->getJson('/api/partner/rules')->assertOk()->json('data')))->not->toContain('nocode.a_desk.');

    // The agreement ends: no more publishing, but its clients keep the app.
    ($this->enable)($this->w->partnerA, 'disable');
    expect($this->asToken($c1)->getJson("/api/organizations/{$this->w->c1->id}/nocode/apps")->assertOk()->json('data.apps.0.install.is_active'))->toBeTrue();
});

it('lets the house approve for a partner with one owner and retire any partner\'s app', function () {
    ($this->enable)($this->w->partnerB);
    $solo = partnerToken(createPartnerStaff($this->w->partnerB, PartnerUserRole::Owner), $this->w->partnerB);
    $sent = ($this->send)($solo, 'b_desk')->assertCreated()->json('data');

    $rows = $this->asToken($this->houseOwner)->getJson('/api/partner/studio/publications?scope=partners&status=pending')->assertOk()->json('data');
    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['key' => 'b_desk', 'partner' => 'Partner B', 'can_approve' => true]);
    expect($this->asToken($this->houseOwner)->getJson('/api/partner/studio/publications')->json('data'))->toBe([]);
    $this->asToken($this->houseOwner)->postJson("/api/partner/studio/publications/{$sent['id']}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
    expect(app(PublishedApps::class)->offered($this->w->partnerB->id)->pluck('key')->all())->toBe(['b_desk']);

    $this->asToken($this->houseOwner)->postJson("/api/partner/studio/publications/{$sent['id']}/retire", ['note' => 'Breaks the platform terms'])
        ->assertOk()->assertJsonPath('data.status', 'retired');
    expect(app(PublishedApps::class)->offered($this->w->partnerB->id))->toHaveCount(0)
        ->and(AuditLog::query()->where('action', 'studio.publication_retired')->value('partner_id'))->toBe($this->w->partnerB->id);
});

it('keeps an app key to the partner that published it first', function () {
    ($this->enable)($this->w->partnerA);
    ($this->enable)($this->w->partnerB);
    StudioAppKey::create(['key' => 'house_desk', 'partner_id' => $this->house->id]);
    ($this->send)($this->maker, 'house_desk')->assertUnprocessable()->assertJsonPath('code', 'key_owned_elsewhere');

    ($this->send)($this->maker, 'a_desk')->assertCreated();
    expect(StudioAppKey::query()->where('key', 'a_desk')->value('partner_id'))->toBe($this->w->partnerA->id);
    $other = partnerToken(createPartnerStaff($this->w->partnerB, PartnerUserRole::Owner), $this->w->partnerB);
    ($this->send)($other, 'a_desk')->assertUnprocessable()->assertJsonPath('code', 'key_owned_elsewhere');
    // The owner sends its next version under the same key.
    $this->asToken($this->checker)->getJson('/api/partner/studio/publications')->assertOk()->assertJsonCount(1, 'data');
});

it('tells the app whether the partner\'s Studio is on, for its menu item (VB-6c-2)', function () {
    $this->asToken($this->houseOwner)->getJson('/api/me')->assertOk()->assertJsonPath('data.context.studio', true);
    $this->asToken($this->maker)->getJson('/api/me')->assertOk()->assertJsonPath('data.context.studio', false);
    ($this->enable)($this->w->partnerA);
    $this->asToken($this->maker)->getJson('/api/me')->assertOk()->assertJsonPath('data.context.studio', true)->assertJsonPath('data.context.is_house', false);
    ($this->enable)($this->w->partnerA, 'disable');
    $this->asToken($this->maker)->getJson('/api/me')->assertOk()->assertJsonPath('data.context.studio', false);
});
