<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Demo\Exceptions\DemoException;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Services\Demos;
use App\Platform\Marketing\Models\Site;
use App\Platform\Marketing\Services\SectorSwitches;
use App\Platform\Partners\HostContext;
use App\Platform\Partners\Models\PartnerDomain;
use App\Platform\Partners\Services\HostResolver;
use App\Platform\Tenancy\Actions\CreateOrganization;
use App\Platform\Tenancy\Enums\MembershipStatus;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/*
 * SHOW-5f: only the platform (house partner) makes demos; no other partner or reseller can
 * (its own client as a demo would never be billed). The platform's demos show on every
 * partner's website and open on its own app address, in its brand; never on a client's address.
 */

function topCompany(Partner $partner, string $name, ?string $sector = 'school'): Organization
{
    return app(CreateOrganization::class)->handle(OrganizationType::Company, ['name' => ['en' => $name], 'sector_key' => $sector], partner: $partner);
}

function partnerAddress(Partner $partner, string $host, ?Organization $client = null): PartnerDomain
{
    $domain = activeDomain($partner, $host, $client);
    app(HostResolver::class)->forget($host);

    return $domain;
}

beforeEach(function () {
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $this->houseOwner = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Owner), $this->house);
    $this->ownerA = partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Owner), $this->w->partnerA);
    $this->school = topCompany($this->house, 'Sunrise School');
    RateLimiter::clear(md5('demo-enter'.'demo-enter:127.0.0.1'));
});

function makeDemo(object $test, ?Organization $client = null): string
{
    return $test->asToken($test->houseOwner)->postJson('/api/partner/demos', ['organization_id' => ($client ?? $test->school)->id])->assertCreated()->json('data.id');
}

it('refuses a demo from any partner or reseller other than the platform (no unbilled clients)', function () {
    $own = topCompany($this->w->partnerA, 'Partner A School');
    $this->asToken($this->ownerA)->postJson('/api/partner/demos', ['organization_id' => $own->id])->assertForbidden()->assertJsonPath('code', 'house_only');

    $ownerB = partnerToken(createPartnerStaff($this->w->partnerB, PartnerUserRole::Owner), $this->w->partnerB);
    $this->asToken($ownerB)->postJson('/api/partner/demos', ['organization_id' => $this->w->g3->id])->assertForbidden()->assertJsonPath('code', 'house_only');

    $id = makeDemo($this);
    $this->asToken($this->ownerA)->deleteJson("/api/partner/demos/{$id}", ['reason' => 'Trying to close it'])->assertForbidden();

    expect($own->fresh()->is_demo)->toBeFalse()->and($this->w->g3->fresh()->is_demo)->toBeFalse()
        ->and(Demo::query()->count())->toBe(1)->and(Demo::query()->findOrFail($id)->is_active)->toBeTrue();
    expect(fn () => app(Demos::class)->choose($this->w->partnerA, $own, User::factory()->create()))->toThrow(DemoException::class);
});

it('shows the platform\'s demos on a partner\'s own address, and signs the visitor in there', function () {
    $id = makeDemo($this);
    $demo = Demo::query()->findOrFail($id);
    expect($demo->partner_id)->toBe($this->house->id)->and($this->school->fresh()->is_demo)->toBeTrue()->and($demo->user->is_demo)->toBeTrue()
        ->and(AuditLog::query()->where('action', 'demo.prepared')->where('partner_id', $this->house->id)->exists())->toBeTrue();

    $this->asToken($this->ownerA)->getJson('/api/partner/demos')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('can_manage', false)->assertJsonPath('app_address', null)->assertJsonPath('data.0.url', null);
    partnerAddress($this->w->partnerA, 'erp.partner-a.test');
    $this->asToken($this->ownerA)->getJson('/api/partner/demos')->assertJsonPath('data.0.url', 'https://erp.partner-a.test/demo/school');
    Auth::forgetGuards();

    $this->get('/demo/school')->assertOk();
    $this->get('http://erp.partner-a.test/demo/school')->assertOk()->assertViewIs('demo.enter')->assertSee('Sunrise School');
    $this->post('http://erp.partner-a.test/demo/school/app')->assertRedirect();
    expect(Auth::guard('web')->id())->toBe($demo->user_id);
});

it('opens on a partner\'s address only the platform\'s demos, never its real clients or another partner\'s (partner isolation)', function () {
    makeDemo($this);
    $realClient = topCompany($this->house, 'Paying Client');
    $domain = partnerAddress($this->w->partnerA, 'erp.partner-a.test');
    $host = new HostContext;
    $host->forDomain($domain->load('partner'));

    expect($host->allowsOrganization($this->school->fresh()))->toBeTrue()
        ->and($host->allowsOrganization($realClient))->toBeFalse()
        ->and($host->allowsOrganization($this->w->c4))->toBeFalse()
        ->and($host->allowsOrganization($this->w->c1))->toBeTrue();

    // A client's own address opens no demo at all.
    $clientDomain = partnerAddress($this->w->partnerA, 'erp.g1-school.test', $this->w->g1);
    $clientHost = new HostContext;
    $clientHost->forDomain($clientDomain->load('partner'));
    expect($clientHost->allowsOrganization($this->school->fresh()))->toBeFalse();
    Auth::forgetGuards();
    $this->get('http://erp.g1-school.test/demo/school')->assertNotFound();
    $this->post('http://erp.g1-school.test/demo/school/app')->assertNotFound();
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('follows the partner\'s own website switch on its address, the platform\'s on the platform\'s', function () {
    makeDemo($this);
    partnerAddress($this->w->partnerA, 'erp.partner-a.test');
    $this->asToken($this->ownerA)->postJson('/api/partner/website')->assertCreated();
    $this->asToken($this->ownerA)->patchJson('/api/partner/website', ['base_version' => Site::query()->where('partner_id', $this->w->partnerA->id)->value('version'), 'demos_on' => false])->assertOk();
    Auth::forgetGuards();

    // The platform's address first: one test keeps the address of its last request.
    $this->get('/demo/school')->assertOk();
    $this->get('http://erp.partner-a.test/demo/school')->assertNotFound();
});

it('makes a group the "all" demo', function () {
    $group = createGroup($this->house, 'Demo Holdings');
    createChild($group, OrganizationType::Company, 'Holdings School');
    $this->asToken($this->houseOwner)->postJson('/api/partner/demos', ['organization_id' => $group->id])->assertCreated()->assertJsonPath('data.product', Demos::ALL);
    Auth::forgetGuards();

    $this->get('/demo/all')->assertOk()->assertViewIs('demo.enter');
});

it('refuses a client inside a group, a second demo for a sector, the same client twice, one without a sector or not active', function () {
    $group = createGroup($this->house, 'House Group');
    $inside = createChild($group, OrganizationType::Company, 'Inside');
    $this->asToken($this->houseOwner)->postJson('/api/partner/demos', ['organization_id' => $inside->id])->assertUnprocessable()->assertJsonPath('code', 'not_top');
    $this->asToken($this->houseOwner)->postJson('/api/partner/demos', ['organization_id' => $this->w->g3->id])->assertNotFound()->assertJsonPath('code', 'not_found');

    makeDemo($this);
    $this->asToken($this->houseOwner)->postJson('/api/partner/demos', ['organization_id' => topCompany($this->house, 'Second School')->id])
        ->assertStatus(409)->assertJsonPath('code', 'taken')->assertJsonPath('message', fn (string $text) => str_contains($text, 'Sunrise School'));
    $this->asToken($this->houseOwner)->postJson('/api/partner/demos', ['organization_id' => $this->school->id])->assertStatus(409)->assertJsonPath('code', 'already_demo');

    $bare = topCompany($this->house, 'No Sector', 'general');
    $bare->forceFill(['sector_key' => null])->saveQuietly();
    $this->asToken($this->houseOwner)->postJson('/api/partner/demos', ['organization_id' => $bare->id])->assertUnprocessable()->assertJsonPath('code', 'no_sector');

    $closed = topCompany($this->house, 'Closed Clinic', 'hospital');
    $closed->forceFill(['status' => 'suspended'])->saveQuietly();
    $this->asToken($this->houseOwner)->postJson('/api/partner/demos', ['organization_id' => $closed->id])->assertUnprocessable()->assertJsonPath('code', 'not_active');
});

it('validates the choice: a client is required and nothing else is accepted', function () {
    $this->asToken($this->houseOwner)->postJson('/api/partner/demos', [])->assertUnprocessable()->assertJsonValidationErrors('organization_id');
    $this->asToken($this->houseOwner)->postJson('/api/partner/demos', ['organization_id' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('organization_id');
    $this->asToken($this->houseOwner)->postJson('/api/partner/demos', ['organization_id' => $this->school->id, 'partner_id' => $this->w->partnerA->id])->assertUnprocessable();
    expect(Demo::query()->count())->toBe(0);
});

it('lets the platform\'s staff see the demos and only its owners change them', function () {
    $sales = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Sales), $this->house);
    $id = makeDemo($this);

    $this->asToken($sales)->getJson('/api/partner/demos')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('can_manage', false);
    $this->asToken($this->houseOwner)->getJson('/api/partner/demos')->assertJsonPath('can_manage', true);
    $this->asToken($sales)->postJson('/api/partner/demos', ['organization_id' => topCompany($this->house, 'Clinic', 'hospital')->id])->assertForbidden();
    $this->asToken($sales)->deleteJson("/api/partner/demos/{$id}", ['reason' => 'Trying to close it'])->assertForbidden();

    // A client's own user is not partner staff at all.
    $member = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->asToken($member)->getJson('/api/partner/demos')->assertForbidden();
});

it('closes a demo with a reason, keeping the client and its data, and brings the same visitor back', function () {
    $id = makeDemo($this);
    $demo = Demo::query()->findOrFail($id);

    $this->asToken($this->houseOwner)->deleteJson("/api/partner/demos/{$id}", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->asToken($this->houseOwner)->deleteJson("/api/partner/demos/{$id}", ['reason' => 'Showing a new school next month'])->assertOk();

    expect($demo->fresh()->is_active)->toBeFalse()
        ->and($this->school->fresh())->not->toBeNull()->is_demo->toBeFalse()
        ->and(OrganizationMembership::query()->where('user_id', $demo->user_id)->where('organization_id', $this->school->id)->value('status'))->toBe(MembershipStatus::Suspended)
        ->and(AuditLog::query()->where('action', 'demo.removed')->where('reason', 'Showing a new school next month')->exists())->toBeTrue();
    // A partner no longer sees a closed demo.
    $this->asToken($this->ownerA)->getJson('/api/partner/demos')->assertJsonCount(0, 'data');
    Auth::forgetGuards();
    $this->get('/demo/school')->assertNotFound();

    expect(makeDemo($this))->toBe($id)
        ->and(User::query()->where('email', 'demo.school@demo.invalid')->count())->toBe(1)
        ->and(OrganizationMembership::query()->where('user_id', $demo->user_id)->where('organization_id', $this->school->id)->value('status'))->toBe(MembershipStatus::Active);
});

it('links a demo on a partner\'s website only once the platform has it and the partner its own app address', function () {
    $this->asToken($this->ownerA)->postJson('/api/partner/website')->assertCreated();
    $site = Site::query()->where('partner_id', $this->w->partnerA->id)->firstOrFail();
    $link = fn () => app(SectorSwitches::class)->cards($site->fresh(), [['title' => 'Schools', 'url' => 'app:/demo/school']])[0]['url'];

    expect($link())->toBeNull();
    makeDemo($this);
    expect($link())->toBeNull();
    partnerAddress($this->w->partnerA, 'erp.partner-a.test');
    expect($link())->toBe('app:/demo/school');
});
