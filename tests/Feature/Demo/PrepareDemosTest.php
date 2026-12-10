<?php

use App\Models\User;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Services\Demos;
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
 */

beforeEach(function () {
    $this->seed(DatabaseSeeder::BASE);
    $this->owner = User::factory()->create();
    Partner::query()->where('is_house', true)->firstOrFail();
});

it('makes one read-only demo per product, the school with its website', function () {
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
        ->and($demos->firstWhere('product', Demos::ALL)->organization_id)->toBe(DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first())->id)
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
});

it('adds only what is missing when run again', function () {
    $first = app(Demos::class)->prepare($this->owner);
    $companies = Organization::query()->count();
    Demo::query()->where('product', 'retail')->delete();
    // The earlier run stopped before the visitor account was made.
    $visitor = User::query()->where('email', 'demo.retail@demo.invalid')->sole();
    OrganizationMembership::query()->where('user_id', $visitor->id)->delete();
    $visitor->forceDelete();

    expect(app(Demos::class)->prepare($this->owner)->pluck('product')->sort()->values()->all())->toBe($first->pluck('product')->sort()->values()->all())
        ->and(Organization::query()->count())->toBe($companies);
});

it('never touches a person who signs up while the demos are made', function () {
    $joined = null;
    Organization::created(function () use (&$joined) {
        $joined ??= User::factory()->create(['email' => 'real.person@example.com', 'password' => 'Their-Own-9']);
    });

    app(Demos::class)->prepare($this->owner);

    expect($joined->fresh()->is_demo)->toBeFalse()->and(Hash::check('Their-Own-9', $joined->fresh()->password))->toBeTrue();
});

it('keeps the known passwords on a developer\'s own copy when asked', function () {
    app(Demos::class)->prepare($this->owner, keepLogins: true);

    $shopOwner = User::query()->where('email', 'shop.owner@demo.test')->first();
    expect($shopOwner->is_demo)->toBeTrue()->and(Hash::check(DemoStockSeeder::PASSWORD, $shopOwner->password))->toBeTrue();
});

it('adds the demos next to the platform\'s real clients and never touches them', function () {
    $house = Partner::query()->where('is_house', true)->firstOrFail();
    $real = createChild(createGroup($house, 'Real Group'), OrganizationType::Company, 'Real Ltd', ['sector_key' => 'general']);
    $before = $real->fresh()->only(['sector_key', 'plan_key', 'parent_id']);
    $realGroup = $real->parent()->first()->only(['plan_key']);

    $demos = app(Demos::class)->prepare($this->owner);

    expect($demos->pluck('product')->all())->toContain('school', 'hospital', 'retail')
        ->and($demos->pluck('organization_id'))->not->toContain($real->id)
        ->and($real->fresh()->only(['sector_key', 'plan_key', 'parent_id']))->toBe($before)
        ->and($real->parent()->first()->only(['plan_key']))->toBe($realGroup)
        ->and($real->parent()->first()->is_demo)->toBeFalse()
        ->and($real->memberships()->count())->toBe(0);
});
