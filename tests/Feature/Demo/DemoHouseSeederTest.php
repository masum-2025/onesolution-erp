<?php

use App\Models\User;
use App\Platform\Marketing\Models\Site;
use App\Platform\Tenancy\Models\Partner;
use App\Platform\Tenancy\Models\PartnerUser;
use Database\Seeders\DemoHouseSeeder;
use Database\Seeders\HousePartnerSeeder;
use Database\Seeders\RulesSeeder;
use Illuminate\Support\Facades\Hash;

/*
 * The local demo house (One Solutions): an owner for the partner console and the
 * published company website, so a fresh database still shows the site; run twice, it adds nothing.
 */

it('gives the house partner an owner and a published website, once', function () {
    $this->seed([HousePartnerSeeder::class, RulesSeeder::class]);
    $this->seed(DemoHouseSeeder::class);
    $this->seed(DemoHouseSeeder::class);

    $house = Partner::query()->where('is_house', true)->sole();
    $owner = User::query()->where('email', DemoHouseSeeder::EMAIL)->sole();

    expect(Hash::check(DemoHouseSeeder::PASSWORD, $owner->password))->toBeTrue()
        ->and(PartnerUser::query()->where('partner_id', $house->id)->where('user_id', $owner->id)->sole()->role->value)->toBe('owner');

    $site = Site::query()->where('partner_id', $house->id)->sole();
    expect($site->status)->toBe(Site::PUBLISHED)
        ->and(collect($site->published['pages'])->firstWhere('is_home', true))->not->toBeNull();
});

it('adds nothing outside local and testing', function () {
    $this->seed(HousePartnerSeeder::class);
    app()->detectEnvironment(fn () => 'production');

    try {
        // Called directly: db:seed itself asks for confirmation in production.
        app()->call([new DemoHouseSeeder, 'run']);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }

    expect(User::query()->where('email', DemoHouseSeeder::EMAIL)->exists())->toBeFalse()
        ->and(Site::query()->count())->toBe(0);
});
