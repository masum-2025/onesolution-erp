<?php

use App\Models\User;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Models\DemoPerson;
use App\Platform\Demo\Services\DemoPeople;
use App\Platform\Demo\Services\Demos;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Enums\AccessScope;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use App\Platform\Tenancy\Models\Partner;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoHierarchySeeder;
use Database\Seeders\DemoStockSeeder;
use Illuminate\Support\Facades\Hash;
use Modules\EduWebsite\Models\Site;

/*
 * RELEASE-2: the demos are made from the house partner's demo companies, one per
 * product (sector); everyone in them is read-only with no known password (a live
 * server), the demo school gets a published website, and the demo group is never billed.
 *
 * Making the demos takes many minutes, so one test makes them once and checks
 * everything that run must do; only a developer's copy (known passwords) needs its own.
 */

beforeEach(function () {
    $this->seed(DatabaseSeeder::BASE);
    $this->owner = User::factory()->create();
    Partner::query()->where('is_house', true)->firstOrFail();
});

it('makes one read-only demo per product beside the real clients, and adds only what is missing when run again', function () {
    // The platform's real client, and a person who signs up while the demos are made: never touched.
    $house = Partner::query()->where('is_house', true)->firstOrFail();
    $real = createChild(createGroup($house, 'Real Group'), OrganizationType::Company, 'Real Ltd', ['sector_key' => 'general']);
    $before = $real->fresh()->only(['sector_key', 'plan_key', 'parent_id']);
    $realGroup = $real->parent()->first()->only(['plan_key']);
    $joined = null;
    Organization::created(function () use (&$joined) {
        $joined ??= User::factory()->create(['email' => 'real.person@example.com', 'password' => 'Their-Own-9']);
    });

    $demos = app(Demos::class)->prepare($this->owner);

    expect($demos->pluck('product')->all())->toContain('school', 'college', 'university', 'madrasa', 'coaching', 'hospital', 'diagnostic', 'pharmacy', 'retail', 'distribution', 'vehicle_dealer', 'garments', 'factory', 'general')
        ->and(User::query()->where('is_demo', true)->count())->toBeGreaterThan(3)
        ->and($this->owner->fresh()->is_demo)->toBeFalse()
        // The healthcare demos link one another (SHOW-5b).
        ->and(app(Demos::class)->besides($demos->firstWhere('product', 'hospital'))->pluck('product')->sort()->values()->all())->toBe(['diagnostic', 'pharmacy'])
        // And the trade demos (SHOW-5c).
        ->and(app(Demos::class)->besides($demos->firstWhere('product', 'distribution'))->pluck('product')->sort()->values()->all())->toBe(['retail', 'vehicle_dealer'])
        // And the manufacturing demos (SHOW-5d).
        ->and(app(Demos::class)->besides($demos->firstWhere('product', 'garments'))->pluck('product')->all())->toBe(['factory'])
        // The general package's demo stands alone (no other demo in its group).
        ->and(app(Demos::class)->besides($demos->firstWhere('product', 'general'))->all())->toBe([])
        // SHOW-5e-2: "/demo/all" is the demo group, its visitor owning every company under it, beside every other demo.
        ->and($demos->firstWhere('product', Demos::ALL)->organization_id)->toBe(DemoHierarchySeeder::group($house)->id)
        ->and(OrganizationMembership::query()->where('user_id', $demos->firstWhere('product', Demos::ALL)->user_id)->sole()->access_scope)->toBe(AccessScope::Descendants)
        ->and(app(Demos::class)->besides($demos->firstWhere('product', Demos::ALL))->count())->toBe($demos->count() - 1);
    // A live server: the seeders' known passwords no longer work.
    $shopOwner = User::query()->where('email', 'shop.owner@demo.test')->first();
    expect($shopOwner->is_demo)->toBeTrue()->and(Hash::check(DemoStockSeeder::PASSWORD, $shopOwner->password))->toBeFalse();

    $school = Demo::query()->where('product', 'school')->first();
    $site = Site::withoutGlobalScopes()->where('organization_id', $school->organization_id)->first();
    expect($site->status)->toBe(Site::PUBLISHED)->and($site->slug)->toBe('demo-school');

    // The page offers the website and the login; a product without a website only the login.
    expect(Site::withoutGlobalScopes()->pluck('template', 'slug')->all())->toMatchArray(['demo-college' => 'campus', 'demo-university' => 'campus', 'demo-madrasa' => 'madrasa', 'demo-coaching' => 'minimal']);
    // The sector's other demos are one click away; another sector's are not offered.
    $this->get('/demo/school')->assertSee(url('/demo/coaching'), false)->assertDontSee(url('/demo/hospital'), false);
    $this->get('/demo/school')->assertOk()->assertSee(url('/s/demo-school'), false)->assertSee('method="post"', false);
    $this->get('/s/demo-school')->assertOk()->assertSee('class="demo-bar"', false)->assertSee('href="'.url('/demo/school').'"', false);
    $this->get('/demo/retail')->assertOk()->assertDontSee('btn second', false)->assertSee('method="post"', false);
    // SHOW-5a: the demo group is marked, so billing leaves it out.
    expect($school->organization->parent->is_demo)->toBeTrue();

    // SHOW-5h: each demo can be seen as its people, one per role, all read-only demo people; "all" has none.
    foreach (['school', 'hospital', 'distribution', 'garments'] as $product) {
        $people = DemoPerson::query()->with('membership.user')->where('demo_id', $demos->firstWhere('product', $product)->id)->get();
        expect($people)->not->toBeEmpty()
            ->and($people->every(fn (DemoPerson $person) => $person->membership->user->is_demo && str_ends_with($person->membership->user->email, '@demo.test')))->toBeTrue()
            ->and($people->pluck('role_id')->filter()->duplicates())->toBeEmpty();
    }
    expect(DemoPerson::query()->where('demo_id', $demos->firstWhere('product', Demos::ALL)->id)->exists())->toBeFalse();

    // SHOW-5h-2: the portal people, one per kind of record and relation, each linked to one record of its own only.
    $portal = fn (string $product) => DemoPerson::query()->with('membership')->where('demo_id', $demos->firstWhere('product', $product)->id)->where('kind', 'portal')->get()
        ->map(fn (DemoPerson $person) => app(DemoPeople::class)->link($person->membership))->filter();
    expect($portal('school')->map(fn (PortalLink $link) => $link->subject_type.':'.$link->relation)->all())->toContain('education.student:guardian', 'education.student:self')
        ->and($portal('hospital')->pluck('subject_type')->all())->toContain('patients.patient')
        ->and($portal('distribution')->pluck('subject_type')->all())->toContain('dealer_network.dealer');
    $links = PortalLink::query()->where('status', PortalLink::ACTIVE)->get();
    expect($links)->not->toBeEmpty()
        ->and($links->groupBy('membership_id')->every(fn ($own) => $own->count() === 1))->toBeTrue()
        ->and($links->groupBy(fn (PortalLink $link) => $link->subject_type.':'.$link->subject_id)->every(fn ($same) => $same->count() === 1))->toBeTrue()
        ->and($links->every(fn (PortalLink $link) => str_ends_with(User::query()->find($link->user_id)->email, '@demo.test') && User::query()->find($link->user_id)->is_demo))->toBeTrue();
    $portalLinks = $links->count();

    // The real client and the person who signed up meanwhile are as they were.
    expect($demos->pluck('organization_id'))->not->toContain($real->id)
        ->and($real->fresh()->only(['sector_key', 'plan_key', 'parent_id']))->toBe($before)
        ->and($real->parent()->first()->only(['plan_key']))->toBe($realGroup)
        ->and($real->parent()->first()->is_demo)->toBeFalse()
        ->and($real->memberships()->count())->toBe(0)
        ->and($joined->fresh()->is_demo)->toBeFalse()->and(Hash::check('Their-Own-9', $joined->fresh()->password))->toBeTrue();

    // Run again: only what is missing comes back (an earlier run stopped before the retail visitor was made).
    $companies = Organization::query()->count();
    $people = DemoPerson::query()->count();
    Demo::query()->where('product', 'retail')->delete();
    $visitor = User::query()->where('email', 'demo.retail@demo.invalid')->sole();
    OrganizationMembership::query()->where('user_id', $visitor->id)->delete();
    $visitor->forceDelete();

    expect(app(Demos::class)->prepare($this->owner)->pluck('product')->sort()->values()->all())->toBe($demos->pluck('product')->sort()->values()->all())
        ->and(Organization::query()->count())->toBe($companies)
        ->and(DemoPerson::query()->count())->toBe($people)
        ->and(PortalLink::query()->where('status', PortalLink::ACTIVE)->count())->toBe($portalLinks);
});

it('keeps the known passwords on a developer\'s own copy when asked', function () {
    app(Demos::class)->prepare($this->owner, keepLogins: true);

    $shopOwner = User::query()->where('email', 'shop.owner@demo.test')->first();
    expect($shopOwner->is_demo)->toBeTrue()->and(Hash::check(DemoStockSeeder::PASSWORD, $shopOwner->password))->toBeTrue();
});
