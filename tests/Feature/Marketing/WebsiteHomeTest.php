<?php

use App\Models\User;
use App\Platform\Marketing\Models\Site;
use App\Platform\Partners\Models\PartnerDomain;
use App\Platform\Partners\Services\HostResolver;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\URL;

/*
 * MKT-6: a guest opening "/" of an app address sees the company website first
 * (its menu has the sign-in link); signed-in people, every other path and a
 * client's own address (ClientHomeTest) open the app as before. Off unless configured.
 */

beforeEach(function () {
    config(['marketing.hosts' => 'marketing.test', 'marketing.url' => 'https://www.onesolutions.test', 'marketing.home_redirect' => true]);
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    foreach ([$this->house, $this->w->partnerA] as $partner) {
        $token = partnerToken(createPartnerStaff($partner, PartnerUserRole::Owner), $partner);
        $this->asToken($token)->postJson('/api/partner/website')->assertCreated();
        $this->asToken($token)->postJson('/api/partner/website/publish')->assertOk();
    }
    $this->app['auth']->forgetGuards();
});

function homeDomain(Partner $partner, string $host, string $serves, ?string $organizationId = null): void
{
    PartnerDomain::create(['partner_id' => $partner->id, 'organization_id' => $organizationId, 'host' => $host, 'serves' => $serves, 'status' => 'active', 'verification_token' => 'x', 'verified_at' => now()]);
    app(HostResolver::class)->forget($host);
}

function openHome(object $test, string $url)
{
    $response = $test->get($url);
    URL::forceRootUrl(config('app.url'));

    return $response;
}

it('sends a guest on the platform address to the platform website, and keeps sign-in in the app', function () {
    $this->get('/')->assertRedirect('https://www.onesolutions.test');
    $this->get('/login')->assertOk()->assertViewIs('app');
    $this->get('/signup')->assertOk()->assertViewIs('app');
});

it('opens the app for someone signed in', function () {
    $this->actingAs(User::factory()->create(), 'web')->get('/')->assertOk()->assertViewIs('app');
});

it('changes nothing when switched off or when the site is not published', function () {
    config(['marketing.home_redirect' => false]);
    $this->get('/')->assertOk()->assertViewIs('app');

    config(['marketing.home_redirect' => true]);
    Site::query()->where('partner_id', $this->house->id)->update(['status' => 'draft']);
    $this->get('/')->assertOk()->assertViewIs('app');
});

it('uses the first marketing host when the platform site has no set address', function () {
    config(['marketing.url' => '']);
    $this->get('/')->assertRedirect('https://marketing.test');
});

it('sends a guest on a partner\'s app address only to that partner\'s own website', function () {
    homeDomain($this->w->partnerA, 'erp.partner-a.test', 'app');
    homeDomain($this->w->partnerA, 'www.partner-a.test', 'website');
    homeDomain($this->w->partnerB, 'erp.partner-b.test', 'app');

    openHome($this, 'http://erp.partner-a.test/')->assertRedirect('https://www.partner-a.test');
    // Partner B has no website: its app opens, never the platform's or another partner's site.
    openHome($this, 'http://erp.partner-b.test/')->assertOk()->assertViewIs('app');
});

it('never shows a partner\'s website on a client\'s own address', function () {
    homeDomain($this->w->partnerA, 'www.partner-a.test', 'website');
    homeDomain($this->w->partnerA, 'erp.client-one.test', 'app', $this->w->g1->id);

    openHome($this, 'http://erp.client-one.test/')->assertOk()->assertViewIs('app');
});
