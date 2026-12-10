<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Services\Demos;
use App\Platform\Marketing\Models\Site;
use App\Platform\Partners\Models\PartnerDomain;
use App\Platform\Partners\Services\HostResolver;
use App\Platform\Sites\Contracts\OrganizationWebsite;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/*
 * RELEASE-2: "/demo/{product}" offers the demo company's website (when a module
 * gives it one) and one button into the demo software, signed in as a read-only visitor. Only on the platform's own address; demo accounts never write.
 */

function demoFor(Organization $company, string $product = 'school'): Demo
{
    $visitor = createMember($company);
    $visitor->forceFill(['is_demo' => true])->save();

    return Demo::create(['partner_id' => demoHouse()->id, 'product' => $product, 'organization_id' => $company->id, 'user_id' => $visitor->id]);
}

/** The platform's own address opens the house partner's demos (SHOW-5f). */
function demoHouse(): Partner
{
    return Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
}

beforeEach(function () {
    $this->w = tenancyWorld();
    RateLimiter::clear(md5('demo-enter'.'demo-enter:127.0.0.1'));
});

it('shows a friendly page for a product without a demo', function () {
    $this->get('/demo/garments')->assertNotFound()->assertViewIs('demo.missing');
    $this->post('/demo/garments/app')->assertNotFound();
});

it('offers only the demo login when the demo company has no website, as a form button (no sign-in by link)', function () {
    demoFor($this->w->c1);

    $this->get('/demo/school/app')->assertRedirect(url('/demo/school'));
    $this->get('/demo/school')->assertOk()->assertViewIs('demo.enter')
        ->assertSee('method="post"', false)->assertDontSee('btn second', false)->assertHeader('X-Robots-Tag', 'noindex');
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('offers the demo company\'s website and the demo login when a module gives it one', function () {
    demoFor($this->w->c1);
    $site = new class implements OrganizationWebsite
    {
        public function address(Organization $organization): ?string
        {
            return 'https://example.test/s/demo-school';
        }
    };
    app()->instance($site::class, $site);
    app()->tag([$site::class], OrganizationWebsite::TAG);

    $this->get('/demo/school')->assertOk()->assertSee('https://example.test/s/demo-school', false)->assertSee('method="post"', false);
});

it('signs the visitor in to the demo company and records it', function () {
    $demo = demoFor($this->w->c1);

    $this->post('/demo/school/app')->assertRedirect(url('/'));

    expect(Auth::guard('web')->id())->toBe($demo->user_id)
        ->and(AuditLog::query()->where('action', 'demo.entered')->where('organization_id', $this->w->c1->id)->exists())->toBeTrue();
});

it('lets a demo account read but never write', function () {
    $demo = demoFor($this->w->c1);
    $this->post('/demo/school/app');

    $this->getJson('/api/me')->assertOk();
    $this->patchJson('/api/me/account', ['name' => 'Changed'])->assertForbidden()->assertJsonPath('code', 'demo_read_only');
    $this->deleteJson('/api/me/sessions')->assertForbidden();
    expect($demo->user->fresh()->name)->not->toBe('Changed');
    // Signing out stays open.
    $this->postJson('/session/logout')->assertOk();
});

it('leaves everyone else\'s writes alone', function () {
    $owner = createMember($this->w->c2);
    $this->actingAs($owner, 'web')->patchJson('/api/me/account', ['name' => 'Real owner'])->assertJsonMissing(['code' => 'demo_read_only']);
});

it('limits how often one address enters a demo', function () {
    config(['demo.per_minute' => 1]);
    demoFor($this->w->c1);

    $this->post('/demo/school/app')->assertRedirect();
    Auth::guard('web')->logout();
    $this->post('/demo/school/app')->assertStatus(429)->assertViewIs('demo.busy');
});

// SHOW-5f: a partner's own address shows the platform's demos (PartnerDemosTest); a client's never.
it('never opens the platform\'s demos on a client\'s own address (tenant isolation)', function () {
    demoFor($this->w->c1);
    PartnerDomain::create(['partner_id' => $this->w->partnerB->id, 'organization_id' => $this->w->g3->id, 'host' => 'erp.partner-b.test', 'serves' => 'app', 'status' => 'active', 'verification_token' => 'x', 'verified_at' => now()]);
    app(HostResolver::class)->forget('erp.partner-b.test');

    $this->get('http://erp.partner-b.test/demo/school')->assertNotFound();
    $this->post('http://erp.partner-b.test/demo/school/app')->assertNotFound();
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('does nothing for an inactive demo', function () {
    demoFor($this->w->c1)->update(['is_active' => false]);

    $this->get('/demo/school')->assertNotFound();
});

/** SHOW-5e-2: the multi-sector demo, a read-only visitor who owns the whole group. */
function demoForGroup(Organization $group): Demo
{
    $visitor = User::factory()->create(['is_demo' => true]);
    app(AddMember::class)->handle($group, $visitor, MembershipType::Owner, AccessScope::Descendants);

    return Demo::create(['partner_id' => demoHouse()->id, 'product' => Demos::ALL, 'organization_id' => $group->id, 'user_id' => $visitor->id, 'sort_order' => 9]);
}

it('offers the whole demo group at /demo/all with every demo company inside it', function () {
    demoFor($this->w->c1);
    demoForGroup($this->w->g1);

    $this->get('/demo/all')->assertOk()->assertViewIs('demo.enter')
        ->assertSee(__('demo.enter.inside'))->assertSee('/demo/school', false)->assertSee('method="post"', false);
    // A sector demo does not list the group one as "more demos".
    $this->get('/demo/school')->assertOk()->assertDontSee('/demo/all', false);
});

it('signs the group visitor in at the group, lets it switch to the group\'s companies only, and never write', function () {
    $demo = demoForGroup($this->w->g1);

    $this->post('/demo/all/app')->assertRedirect(url('/'));
    expect(Auth::guard('web')->id())->toBe($demo->user_id)
        ->and(AuditLog::query()->where('action', 'demo.entered')->where('organization_id', $this->w->g1->id)->exists())->toBeTrue();

    $this->postJson('/session/context', ['organization_id' => $this->w->c2->id])->assertOk();
    // Tenant isolation: another group of the same partner, and another partner's group, stay closed.
    $this->postJson('/session/context', ['organization_id' => $this->w->c3->id])->assertForbidden();
    $this->postJson('/session/context', ['organization_id' => $this->w->c4->id])->assertForbidden();
    $this->patchJson('/api/me/account', ['name' => 'Changed'])->assertForbidden()->assertJsonPath('code', 'demo_read_only');
});

it('closes /demo/all with the website\'s demos, and on a client\'s own address', function () {
    demoForGroup($this->w->g1);
    // A client's own address first: a test's later short addresses go to the host it last asked.
    PartnerDomain::create(['partner_id' => $this->w->partnerB->id, 'organization_id' => $this->w->g3->id, 'host' => 'erp.partner-b.test', 'serves' => 'app', 'status' => 'active', 'verification_token' => 'x', 'verified_at' => now()]);
    app(HostResolver::class)->forget('erp.partner-b.test');
    $this->get('http://erp.partner-b.test/demo/all')->assertNotFound();
    $this->post('http://erp.partner-b.test/demo/all/app')->assertNotFound();
    $platform = rtrim((string) config('app.url'), '/');

    // The platform's website turns its demos off (SHOW-1): the group demo closes with them.
    $house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $owner = partnerToken(createPartnerStaff($house, PartnerUserRole::Owner), $house);
    $this->get($platform.'/demo/all')->assertOk();
    $this->asToken($owner)->postJson($platform.'/api/partner/website')->assertCreated();
    $this->asToken($owner)->patchJson($platform.'/api/partner/website', ['base_version' => Site::query()->where('partner_id', $house->id)->value('version'), 'demos_on' => false])->assertOk();
    $this->flushHeaders();
    Auth::forgetGuards();
    $this->get($platform.'/demo/all')->assertNotFound();
    expect(Auth::guard('web')->check())->toBeFalse();
});
