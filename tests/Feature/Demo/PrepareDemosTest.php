<?php

use App\Models\User;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Services\Demos;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Partner;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoStockSeeder;
use Illuminate\Support\Facades\Hash;
use Modules\EduWebsite\Models\Site;

/*
 * RELEASE-2: the demos are made from the house partner's demo companies, one per
 * product (sector); everyone in them is read-only with no known password (a live
 * server), and the demo school gets a published website shown first.
 */

beforeEach(function () {
    $this->seed(DatabaseSeeder::BASE);
    $this->owner = User::factory()->create();
    Partner::query()->where('is_house', true)->firstOrFail();
});

it('makes one read-only demo per product, the school with its website first', function () {
    $demos = app(Demos::class)->prepare($this->owner);

    expect($demos->pluck('product')->all())->toContain('school', 'hospital', 'retail')
        ->and(User::query()->where('is_demo', true)->count())->toBeGreaterThan(3)
        ->and($this->owner->fresh()->is_demo)->toBeFalse();
    // A live server: the seeders' known passwords no longer work.
    $shopOwner = User::query()->where('email', 'shop.owner@demo.test')->first();
    expect($shopOwner->is_demo)->toBeTrue()->and(Hash::check(DemoStockSeeder::PASSWORD, $shopOwner->password))->toBeFalse();

    $school = Demo::query()->where('product', 'school')->first();
    $site = Site::withoutGlobalScopes()->where('organization_id', $school->organization_id)->first();
    expect($site->status)->toBe(Site::PUBLISHED)->and($site->slug)->toBe('demo-school');

    $this->get('/demo/school')->assertRedirect(url('/s/demo-school'));
    $this->get('/s/demo-school')->assertOk()->assertSee('class="demo-bar"', false)->assertSee(url('/demo/school/app'), false);
    // A product without a website opens the software page.
    $this->get('/demo/retail')->assertRedirect(url('/demo/retail/app'));
});

it('runs once only', function () {
    app(Demos::class)->prepare($this->owner);
    $count = Demo::query()->count();

    expect(app(Demos::class)->prepare($this->owner))->toHaveCount($count)
        ->and(Demo::query()->count())->toBe($count);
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
        ->and($real->memberships()->count())->toBe(0);
});
