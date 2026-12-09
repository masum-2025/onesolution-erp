<?php

use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoDistributionSeeder;
use Database\Seeders\DemoHierarchySeeder;
use Database\Seeders\DemoModulesSeeder;
use Database\Seeders\DemoMotorsSeeder;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Services\Network;
use Modules\DealerSales\Models\CreditRequest;
use Modules\DealerSales\Models\DealerCollection;
use Modules\DealerSales\Models\Delivery;
use Modules\DealerSales\Models\Order;
use Modules\DealerSales\Models\SalesReturn;
use Modules\DealerSales\Services\SalesBooks;
use Modules\FieldForce\Models\Visit;
use Modules\Pos\Models\Sale;
use Modules\Pos\Models\Session;
use Modules\Pos\Services\Tills;
use Modules\FieldForce\Services\Visits;
use Modules\TradeSchemes\Models\CommissionRun;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Models\Target;
use Modules\TradeSchemes\Services\SchemeBooks;

/*
 * SHOW-5c: the demo distributor's month of work, made through the modules' own services on any day;
 * nothing dated after the moment it runs; run twice it adds nothing; nothing leaves the platform.
 */

it('fills the demo distributor with a month of work, once, on any day', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $this->seed([...DatabaseSeeder::BASE, DemoHierarchySeeder::class, DemoModulesSeeder::class]);
    // As Demos::prepare does: a public demo's tree sends nothing.
    DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first())->forceFill(['is_demo' => true])->save();
    $this->seed(DemoDistributionSeeder::class);

    $company = Organization::query()->where('sector_key', 'distribution')->sole();
    $sales = fn (string $model) => app(SalesBooks::class)->query($model, $company);
    $schemes = fn (string $model) => app(SchemeBooks::class)->query($model, $company);
    $dealers = app(Network::class)->query(Dealer::class, $company);

    expect((clone $dealers)->where('status', 'active')->count())->toBe(41)
        ->and((clone $dealers)->where('status', 'pending')->pluck('name')->all())->toBe(['Station Road Agency'])
        ->and($sales(Order::class)->count())->toBeGreaterThan(40)
        ->and($sales(Order::class)->where('status', 'delivered')->count())->toBeGreaterThan(30)
        ->and($sales(Delivery::class)->whereNotNull('invoice_id')->count())->toBeGreaterThan(30)
        ->and($sales(DealerCollection::class)->where('status', 'cleared')->count())->toBeGreaterThan(10)
        ->and($sales(DealerCollection::class)->where('status', 'bounced')->count())->toBe(1)
        ->and($sales(DealerCollection::class)->where('status', 'received')->where('method', 'cheque')->exists())->toBeTrue()
        ->and($sales(CreditRequest::class)->where('kind', 'hold')->where('status', 'approved')->count())->toBe(1)
        ->and($sales(CreditRequest::class)->where('status', 'pending')->count())->toBe(1)
        ->and($sales(SalesReturn::class)->pluck('status')->sort()->values()->all())->toBe(['approved', 'pending'])
        ->and($schemes(Scheme::class)->pluck('status')->sort()->values()->all())->toBe(['active', 'pending'])
        ->and($schemes(Target::class)->where('status', 'active')->count())->toBe(2)
        ->and($schemes(CommissionRun::class)->where('status', 'pending')->count())->toBe(1)
        ->and(app(Visits::class)->query($company)->count())->toBeGreaterThan(150)
        ->and(app(Visits::class)->query($company)->where('outcome', Visit::ORDER)->exists())->toBeTrue()
        // Nothing after the moment it ran, nothing sent.
        ->and(app(Visits::class)->query($company)->where('started_at', '>', now())->exists())->toBeFalse()
        ->and($sales(Order::class)->where('created_at', '>', now())->exists())->toBeFalse()
        ->and(NotificationDelivery::query()->count())->toBe(0);

    // The school beside it in the demo group sees none of the distributor's dealers.
    $school = Organization::query()->where('sector_key', 'school')->sole();
    expect(app(Network::class)->query(Dealer::class, $school)->count())->toBe(0);

    $before = [$sales(Order::class)->count(), $dealers->count()];
    $this->seed(DemoDistributionSeeder::class);
    expect([$sales(Order::class)->count(), app(Network::class)->query(Dealer::class, $company)->count()])->toBe($before);
})->with(['a weekday evening' => '2026-12-09 12:00:00', 'just into a new fiscal year' => '2027-07-03 06:00:00']);

it('fills the demo vehicle dealer with a month of work and its showroom counter, once, on any day', function (string $now) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $this->seed([...DatabaseSeeder::BASE, DemoHierarchySeeder::class, DemoModulesSeeder::class]);
    DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first())->forceFill(['is_demo' => true])->save();
    $this->seed(DemoMotorsSeeder::class);

    $company = Organization::query()->where('sector_key', 'vehicle_dealer')->sole();
    $sales = fn (string $model) => app(SalesBooks::class)->query($model, $company);
    $schemes = fn (string $model) => app(SchemeBooks::class)->query($model, $company);
    $dealers = app(Network::class)->query(Dealer::class, $company);

    expect((clone $dealers)->where('status', 'active')->count())->toBe(10)
        ->and((clone $dealers)->where('status', 'pending')->pluck('name')->all())->toBe(['Gazipur Motors'])
        ->and($sales(Order::class)->where('status', 'delivered')->count())->toBeGreaterThan(20)
        ->and($sales(DealerCollection::class)->where('status', 'cleared')->count())->toBeGreaterThan(5)
        ->and($sales(DealerCollection::class)->where('status', 'bounced')->count())->toBe(1)
        ->and($sales(CreditRequest::class)->where('kind', 'hold')->where('status', 'approved')->count())->toBe(1)
        ->and($sales(SalesReturn::class)->pluck('status')->sort()->values()->all())->toBe(['approved', 'pending'])
        ->and($schemes(Scheme::class)->pluck('status')->sort()->values()->all())->toBe(['active', 'pending'])
        ->and(app(Tills::class)->query(Sale::class, $company)->count())->toBeGreaterThan(60)
        ->and(app(Tills::class)->query(Session::class, $company)->where('status', Session::OPEN)->count())->toBeLessThanOrEqual(1)
        ->and(app(Tills::class)->query(Sale::class, $company)->where('created_at', '>', now())->exists())->toBeFalse()
        ->and(NotificationDelivery::query()->count())->toBe(0);

    $before = $sales(Order::class)->count();
    $this->seed(DemoMotorsSeeder::class);
    expect($sales(Order::class)->count())->toBe($before);
})->with(['a weekday evening' => '2026-12-09 12:00:00', 'just into a new fiscal year' => '2027-07-03 06:00:00']);
