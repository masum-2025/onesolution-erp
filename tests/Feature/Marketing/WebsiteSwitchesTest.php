<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Demo\Models\Demo;
use App\Platform\Marketing\Models\Site;
use App\Platform\Marketing\Services\Websites;
use App\Platform\Packaging\SectorCatalog;
use App\Platform\Partners\Models\PartnerDomain;
use App\Platform\Partners\Services\HostResolver;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\URL;

/*
 * SHOW-1a: the website before sign-in, each sector and the live demos turn on
 * and off from the console, live at once; the same copy answers on a domain,
 * with or without "www.", and in a folder.
 */

beforeEach(function () {
    config(['marketing.hosts' => '', 'marketing.url' => '', 'marketing.home_redirect' => true, 'marketing.on_app_host' => true]);
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $this->owner = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Owner), $this->house);
    $this->asToken($this->owner)->postJson('/api/partner/website')->assertCreated()
        ->assertJsonPath('data.site.demos_on', true)->assertJsonPath('data.site.sectors', null)->assertJsonPath('data.site.website_first', true);
    $this->asToken($this->owner)->postJson('/api/partner/website/publish')->assertOk();
    $this->app['auth']->forgetGuards();
});

function switchSite(object $test, string $token, array $changes)
{
    $version = Site::query()->where('partner_id', $test->house->id)->value('version');
    $response = $test->asToken($token)->patchJson('/api/partner/website', ['base_version' => $version, ...$changes]);
    // The next request is a visitor's.
    $test->flushHeaders();
    Auth::forgetGuards();

    return $response;
}

function switchDemo(object $test): void
{
    $company = $test->w->c1;
    $company->forceFill(['sector_key' => 'school'])->saveQuietly();
    $visitor = createMember($company);
    $visitor->forceFill(['is_demo' => true])->save();
    Demo::create(['product' => 'school', 'organization_id' => $company->id, 'user_id' => $visitor->id]);
}

it('groups every category under a sector named in both languages', function () {
    $catalog = app(SectorCatalog::class);

    expect($catalog->groups()['education'])->toBe(['school', 'college', 'university', 'madrasa', 'coaching'])
        ->and(array_merge(...array_values($catalog->groups())))->toEqualCanonicalizing($catalog->keys());
    foreach (array_keys($catalog->groups()) as $group) {
        expect(trans()->hasForLocale("packaging.sector_groups.{$group}", 'en'))->toBeTrue()
            ->and(trans()->hasForLocale("packaging.sector_groups.{$group}", 'bn'))->toBeTrue();
    }
});

it('opens the app at "/" once the website is turned off, whatever the installer wrote, and back on', function () {
    switchSite($this, $this->owner, ['website_first' => false])->assertOk()->assertJsonPath('data.site.website_first', false);
    $this->get('/')->assertOk()->assertViewIs('app');

    config(['marketing.home_redirect' => false]);
    switchSite($this, $this->owner, ['website_first' => true])->assertOk();
    $this->get('/')->assertOk()->assertSee('href="/site/pricing"', false);

    expect(AuditLog::query()->where('action', 'marketing.site_updated')->count())->toBe(2);
});

it('hides a sector that is off at once, its demo too, without removing anything', function () {
    switchDemo($this);
    $this->get('/site')->assertSee('Schools &amp; colleges', false)->assertSee('/demo/school', false);
    $this->get('/demo/school/app')->assertOk();

    switchSite($this, $this->owner, ['sectors' => ['healthcare']])->assertOk()->assertJsonPath('data.site.sectors', ['healthcare']);
    $this->get('/site')->assertDontSee('Schools &amp; colleges', false)->assertDontSee('/demo/school', false)->assertSee('Hospitals &amp; pharmacies', false);
    $this->get('/demo/school')->assertNotFound();
    $this->get('/demo/school/app')->assertNotFound();
    $this->post('/demo/school/app')->assertNotFound();
    expect(Demo::query()->count())->toBe(1);

    switchSite($this, $this->owner, ['sectors' => null])->assertOk();
    $this->get('/site')->assertSee('Schools &amp; colleges', false);
    $this->get('/demo/school/app')->assertOk();
});

it('closes every demo and its links with the demo switch, keeping the sector cards', function () {
    switchDemo($this);
    switchSite($this, $this->owner, ['demos_on' => false])->assertOk();

    $this->get('/site')->assertSee('Schools &amp; colleges', false)->assertDontSee('/demo/', false);
    $this->get('/demo/school/app')->assertNotFound();
});

it('checks the choices', function () {
    switchSite($this, $this->owner, ['sectors' => []])->assertUnprocessable();
    switchSite($this, $this->owner, ['sectors' => ['space_travel']])->assertUnprocessable();
    switchSite($this, $this->owner, ['demos_on' => 'maybe'])->assertUnprocessable();
});

it('lets only the owner switch, and a partner only its own site (partner isolation)', function () {
    switchSite($this, partnerToken(createPartnerStaff($this->house, PartnerUserRole::Sales), $this->house), ['demos_on' => false])->assertForbidden();

    switchDemo($this);
    $partnerA = partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Owner), $this->w->partnerA);
    $this->asToken($partnerA)->postJson('/api/partner/website')->assertCreated();
    $this->asToken($partnerA)->patchJson('/api/partner/website', ['base_version' => 1, 'demos_on' => false, 'sectors' => ['trade']])->assertOk();
    $this->flushHeaders();
    $this->app['auth']->forgetGuards();

    $house = Site::query()->where('partner_id', $this->house->id)->first();
    expect($house->demos_on)->toBeTrue()->and($house->sectors)->toBeNull();
    $this->get('/demo/school/app')->assertOk();
});

it('sends "www." typed or left out to the configured address, and no other host', function () {
    config(['marketing.hosts' => 'brand.test', 'app.url' => 'https://www.erp-brand.test']);

    $open = function (string $url) {
        $response = $this->get($url);
        URL::forceRootUrl(config('app.url'));

        return $response;
    };
    $open('http://www.brand.test/pricing?x=1')->assertStatus(301)->assertRedirect('http://brand.test/pricing?x=1');
    $open('https://erp-brand.test/login')->assertStatus(301)->assertRedirect('https://www.erp-brand.test/login');
    $open('http://www.other.test/')->assertNotFound();

    // A partner's own verified "www." host is never sent elsewhere.
    PartnerDomain::create(['partner_id' => $this->w->partnerA->id, 'host' => 'www.brand.test', 'serves' => 'app', 'status' => 'active', 'verification_token' => 'x', 'verified_at' => now()]);
    app(HostResolver::class)->forget('www.brand.test');
    $open('http://www.brand.test/login')->assertOk()->assertViewIs('app');
});

it('keeps the folder in every link when a website host or the only address is a folder', function () {
    $folder = ['SCRIPT_NAME' => '/erp/index.php', 'SCRIPT_FILENAME' => '/var/www/erp/index.php', 'PHP_SELF' => '/erp/index.php'];

    $this->call('GET', 'http://localhost/erp/site', server: $folder)->assertOk()
        ->assertSee('href="/erp/site/pricing"', false)->assertSee('/erp/site/assets/site.css', false);
    $this->call('GET', 'http://localhost/erp/?a=1', server: $folder)->assertOk()->assertSee('href="/erp/site/pricing"', false);

    config(['marketing.hosts' => 'brand.test']);
    $this->call('GET', 'http://brand.test/erp/?a=1', server: $folder)->assertOk()
        ->assertSee('href="/erp/pricing"', false)->assertSee('/erp/assets/site.css', false)->assertSee('http://brand.test/erp/', false);
    URL::forceRootUrl(config('app.url'));
});

it('opens the app for someone signed in, on one address too', function () {
    $this->actingAs(User::factory()->create(), 'web')->get('/')->assertOk()->assertViewIs('app');
});

it('starts a new install\'s website with the sectors and demos chosen in the installer', function () {
    $websites = app(Websites::class);
    $actor = User::factory()->create();

    $site = $websites->start($this->w->partnerA, $actor, ['education', 'trade'], false);
    expect($site->fresh())->sectors->toBe(['education', 'trade'])->demos_on->toBeFalse()->status->toBe(Site::PUBLISHED);

    // Every sector ticked is kept as "all", so a sector added later shows too.
    expect($websites->start($this->w->partnerB, $actor, array_keys(app(SectorCatalog::class)->groups()), true)->fresh())
        ->sectors->toBeNull()->demos_on->toBeTrue();
});
