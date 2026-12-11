<?php

use App\Platform\Partners\Models\PartnerDomain;
use App\Platform\Partners\Services\HostResolver;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Partner;

/*
 * RELEASE-2: a copy with one address only (localhost, a shared host, a folder)
 * shows the platform's website inside the app at "/site", and a guest opening
 * "/" goes there first. Its links, files and contact form stay under "/site".
 */

beforeEach(function () {
    config(['marketing.hosts' => '', 'marketing.url' => '', 'marketing.home_redirect' => true, 'marketing.on_app_host' => true]);
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $token = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Owner), $this->house);
    $this->asToken($token)->postJson('/api/partner/website')->assertCreated();
    $this->asToken($token)->postJson('/api/partner/website/publish')->assertOk();
    $this->app['auth']->forgetGuards();
});

it('shows a guest the website right at "/", never kept, and keeps sign-in in the app', function () {
    $home = $this->get('/')->assertOk()->assertSee('href="/site/pricing"', false)->assertHeaderMissing('X-App-Shell')
        // A part of the home page stays on this page, not "/site#solutions".
        ->assertSee('href="#solutions"', false)->assertDontSee('href="/site/#solutions"', false);
    expect($home->headers->get('Cache-Control'))->toContain('no-store')
        // The website's own strict policy, not the app's.
        ->and($home->headers->get('Content-Security-Policy'))->toContain("default-src 'none'");
    // The service worker keeps only this page for opening offline.
    $this->get('/login')->assertOk()->assertViewIs('app')->assertHeader('X-App-Shell', '1');
});

it('serves the website, its pages, files and links under "/site"', function () {
    $home = $this->get('/site')->assertOk();
    $home->assertSee('href="/site/pricing"', false)->assertSee('/site/assets/site.css', false)
        // Sign-in and the demos go to the app itself.
        ->assertSee(rtrim(config('app.url'), '/').'/login', false)
        ->assertSee(rtrim(config('app.url'), '/').'/demo/school', false);

    // From another page, a part of the home page is the home page's address with it.
    $this->get('/site/pricing')->assertOk()->assertSee('href="/site/#solutions"', false);
    $this->get('/site/assets/site.css')->assertOk()->assertHeader('Content-Type', 'text/css; charset=UTF-8');
    $this->get('/site/no-such-page')->assertNotFound();
});

it('can be turned off', function () {
    config(['marketing.on_app_host' => false]);

    $this->get('/site')->assertOk()->assertViewIs('app');
    $this->get('/')->assertOk()->assertViewIs('app');
});

it('is the platform\'s site only on the platform\'s address, never on a partner\'s (partner isolation)', function () {
    PartnerDomain::create(['partner_id' => $this->w->partnerA->id, 'host' => 'erp.partner-a.test', 'serves' => 'app', 'status' => 'active', 'verification_token' => 'x', 'verified_at' => now()]);
    app(HostResolver::class)->forget('erp.partner-a.test');

    $this->get('http://erp.partner-a.test/site')->assertOk()->assertViewIs('app');
});
