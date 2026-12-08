<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Demo\Models\Demo;
use App\Platform\Partners\Models\PartnerDomain;
use App\Platform\Partners\Services\HostResolver;
use App\Platform\Sites\Contracts\OrganizationWebsite;
use App\Platform\Tenancy\Models\Organization;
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

    return Demo::create(['product' => $product, 'organization_id' => $company->id, 'user_id' => $visitor->id]);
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

it('never opens the platform\'s demos on a partner\'s own address (partner isolation)', function () {
    demoFor($this->w->c1);
    PartnerDomain::create(['partner_id' => $this->w->partnerB->id, 'host' => 'erp.partner-b.test', 'serves' => 'app', 'status' => 'active', 'verification_token' => 'x', 'verified_at' => now()]);
    app(HostResolver::class)->forget('erp.partner-b.test');

    $this->get('http://erp.partner-b.test/demo/school')->assertNotFound();
    $this->post('http://erp.partner-b.test/demo/school/app')->assertNotFound();
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('does nothing for an inactive demo', function () {
    demoFor($this->w->c1)->update(['is_active' => false]);

    $this->get('/demo/school')->assertNotFound();
});
