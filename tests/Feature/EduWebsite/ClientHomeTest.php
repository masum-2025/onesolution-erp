<?php

use App\Platform\Partners\Models\PartnerDomain;
use App\Platform\Partners\Services\HostResolver;
use App\Platform\Sites\SiteAddress;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\URL;
use Modules\EduWebsite\Services\Sites;

/*
 * SHOW-5a: a guest opening a client's own address sees that client's published
 * website (with a sign-in link), else the sign-in page. A client's or partner's
 * domain never opens the website of someone else's client.
 */

beforeEach(function () {
    $this->w = tenancyWorld();
    foreach ([$this->w->g1, $this->w->g2, $this->w->g3] as $group) {
        toggles()->enable($group, 'education', 'Test setup');
        toggles()->enable($group, 'edu_website', 'Test setup');
    }
    foreach ([[$this->w->g1, 'erp.client-one.test'], [$this->w->g2, 'erp.client-two.test'], [null, 'erp.partner-a.test']] as [$client, $host]) {
        PartnerDomain::create(['partner_id' => $this->w->partnerA->id, 'organization_id' => $client?->id, 'host' => $host, 'serves' => 'app', 'status' => 'active', 'verification_token' => 'x', 'verified_at' => now()]);
        app(HostResolver::class)->forget($host);
    }
    $this->publish = function (Organization $company, string $slug) {
        $sites = app(Sites::class);
        $owner = createMember($company);
        $site = $sites->start($company, ['slug' => $slug, 'title' => ['en' => $slug], 'template' => 'school', 'default_locale' => 'en'], $owner);
        $sites->publish($company, $site, (int) $site->version, $owner);
    };
    $this->open = function (string $url) {
        $response = $this->get($url);
        // Each request names its own host.
        URL::forceRootUrl(null);

        return $response;
    };
});

it('shows the client\'s published website first, with the way to sign in', function () {
    ($this->publish)($this->w->c1, 'one-school');

    ($this->open)('http://erp.client-one.test/')->assertRedirect('http://erp.client-one.test/s/one-school');
    ($this->open)('http://erp.client-one.test/s/one-school')->assertOk()->assertSee('href="https://erp.client-one.test/login"', false);
    ($this->open)('http://erp.client-one.test/login')->assertOk()->assertViewIs('app');
    // Another client of the same partner has no website.
    ($this->open)('http://erp.client-two.test/')->assertOk()->assertViewIs('app');
});

it('goes to the website\'s own proven domain', function () {
    ($this->publish)($this->w->c1, 'one-school');
    SiteAddress::query()->where('slug', 'one-school')->update(['domain' => 'www.one-school.test', 'domain_verified_at' => now()]);

    ($this->open)('http://erp.client-one.test/')->assertRedirect('https://www.one-school.test');
});

it('opens the app for someone signed in', function () {
    ($this->publish)($this->w->c1, 'one-school');

    $this->actingAs(createMember($this->w->c1), 'web');
    ($this->open)('http://erp.client-one.test/')->assertOk()->assertViewIs('app');
});

it('opens sign-in when the website is not published or the module is off', function () {
    ($this->publish)($this->w->c1, 'one-school');
    toggles()->disable($this->w->g1, 'edu_website', 'Test');
    ($this->open)('http://erp.client-one.test/')->assertOk()->assertViewIs('app');

    $owner = createMember($this->w->c3);
    app(Sites::class)->start($this->w->c3, ['slug' => 'two-school', 'title' => ['en' => 'Two'], 'template' => 'school', 'default_locale' => 'en'], $owner);
    ($this->open)('http://erp.client-two.test/')->assertOk()->assertViewIs('app');
});

it('opens sign-in when the client has several websites', function () {
    ($this->publish)($this->w->c1, 'one-school');
    ($this->publish)(createChild($this->w->g1, OrganizationType::Company, 'Second School'), 'second-school');

    ($this->open)('http://erp.client-one.test/')->assertOk()->assertViewIs('app');
});

it('never opens another client\'s or partner\'s website on a domain (tenant and partner isolation)', function () {
    ($this->publish)($this->w->c1, 'one-school');
    ($this->publish)($this->w->c3, 'two-school');
    ($this->publish)($this->w->c4, 'three-school');

    ($this->open)('http://erp.client-one.test/s/two-school')->assertNotFound();
    ($this->open)('http://erp.client-one.test/s/three-school')->assertNotFound();
    // The partner's domain: its own clients only (c4 is partner B's).
    ($this->open)('http://erp.partner-a.test/s/two-school')->assertOk();
    ($this->open)('http://erp.partner-a.test/s/three-school')->assertNotFound();
    $this->post('http://erp.client-one.test/s/two-school/enquiry')->assertNotFound();
    $this->post('http://erp.client-one.test/s/two-school/apply')->assertNotFound();
});
